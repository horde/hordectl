<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Service\Release;

use Horde\Composer\ComposerJsonFile;
use Horde\Hordectl\Service\Release\BundleSource;
use Horde\Hordectl\Service\Release\ManifestPlanner;
use Horde\Hordectl\Service\Release\ProcessRunner;
use Horde\Hordectl\Service\Release\ReleasePolicy;
use Horde\Http\RequestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use InvalidArgumentException;
use stdClass;

#[CoversClass(ReleasePolicy::class)]
#[CoversClass(ManifestPlanner::class)]
#[CoversClass(BundleSource::class)]
class ReleasePlanningTest extends TestCase
{
    public function testPolicyPrecedenceAndUnknownMetadata(): void
    {
        $file = new ComposerJsonFile('test', '{"extra":{"local":true,"hordectl":{"strategy":"FRAMEWORK_6_0","minimum-stability":"beta","future":42}}}');
        $policy = ReleasePolicy::read($file, null, 'dev');
        self::assertSame('FRAMEWORK_6_0', $policy->strategy);
        self::assertSame('dev', $policy->stability);
        $policy->write($file);
        self::assertTrue($file->get('extra')->local);
        self::assertSame(42, $file->get('extra')->hordectl->future);
        self::assertSame('latest', ReleasePolicy::read(new ComposerJsonFile('test', '{}'))->strategy);
        self::assertSame('stable', ReleasePolicy::read(new ComposerJsonFile('test', '{}'))->stability);
    }

    #[DataProvider('badPolicies')]
    public function testInvalidSavedPolicyIsNotHiddenByOverrides(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        ReleasePolicy::read(new ComposerJsonFile('test', $json), 'latest', 'stable');
    }

    public static function badPolicies(): array
    {
        return [
            ['{"extra":[]}'],
            ['{"extra":null}'],
            ['{"extra":{"hordectl":null}}'],
            ['{"extra":{"hordectl":[]}}'],
            ['{"extra":{"hordectl":{"minimum-stability":true}}}'],
            ['{"extra":{"hordectl":{"minimum-stability":"invalid"}}}'],
            ['{"extra":{"hordectl":{"pinned":"true"}}}'],
        ];
    }

    #[DataProvider('branchPolicies')]
    public function testBranchTransformationAndIdempotence(string $stability, string $constraint): void
    {
        $source = '{"require":{"horde/example":"^5.2 || dev-FRAMEWORK_6_0","vendor/lib":"^1","php":"^8.2"},"prefer-stable":true}';
        $active = '{"require":{"local/plugin":"~2"},"extra":{"local":true},"suggest":{}}';
        $policy = new ReleasePolicy('FRAMEWORK_6_1', $stability);
        $planner = new ManifestPlanner();
        $result = $planner->plan($active, $source, $policy, 'FRAMEWORK_6_1');
        $json = json_decode($result);
        self::assertSame($constraint, $json->require->{'horde/example'});
        self::assertSame('~2', $json->require->{'local/plugin'});
        self::assertSame('^1', $json->require->{'vendor/lib'});
        self::assertSame('^8.2', $json->require->php);
        self::assertSame($stability, $json->{'minimum-stability'});
        self::assertTrue($json->{'prefer-stable'});
        self::assertTrue($json->extra->local);
        self::assertInstanceOf(stdClass::class, $json->suggest);
        self::assertSame($result, $planner->plan($result, $source, $policy, 'FRAMEWORK_6_1'));
    }

    public static function branchPolicies(): array
    {
        return [
            ['stable', '^5.2'], ['rc', '^5.2'], ['beta', '^5.2'], ['alpha', '^5.2'],
            ['dev', '^5.2 || dev-FRAMEWORK_6_1'],
        ];
    }

    public function testTagPreservesPublishedConstraintAndRemovesAbsentStability(): void
    {
        $source = '{"require":{"horde/example":"^5.2 || dev-main"}}';
        $result = json_decode((new ManifestPlanner())->plan('{"minimum-stability":"dev","prefer-stable":true}', $source, new ReleasePolicy('v1.0.0'), null));
        self::assertSame('^5.2 || dev-main', $result->require->{'horde/example'});
        self::assertObjectNotHasProperty('minimum-stability', $result);
        self::assertObjectNotHasProperty('prefer-stable', $result);
        self::assertSame('stable', $result->extra->hordectl->{'minimum-stability'});
    }

    public function testUnsupportedCompatibilityChangeFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ManifestPlanner())->plan('{}', '{"conflict":{"horde/old":"*"}}', new ReleasePolicy(), null);
    }

    public function testDevelopmentOnlyRequirementFailsForStableBranch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ManifestPlanner())->plan('{}', '{"require":{"horde/example":"dev-main"}}', new ReleasePolicy(), 'FRAMEWORK_6_1');
    }

    public function testLatestUsesVersionOrderAndBranchResolutionIsImmutable(): void
    {
        $process = $this->createStub(ProcessRunner::class);
        $process->method('exec')->willReturnCallback(function (string $command, array &$output, int &$status): void {
            $status = 0;
            $output = [
                str_repeat('a', 40) . "\trefs/tags/v1.9.0",
                str_repeat('b', 40) . "\trefs/tags/v1.10.0",
                str_repeat('c', 40) . "\trefs/tags/v2.0.0-beta1",
                str_repeat('d', 40) . "\trefs/heads/FRAMEWORK_6_1",
            ];
        });
        $source = new BundleSource($this->createStub(ClientInterface::class), new RequestFactory(), $process);
        self::assertSame('v1.10.0', $source->resolve(new ReleasePolicy())->ref);
        self::assertSame('v2.0.0-beta1', $source->resolve(new ReleasePolicy('latest', 'beta'))->ref);
        $branch = $source->resolve(new ReleasePolicy('FRAMEWORK_6_1', 'dev'));
        self::assertTrue($branch->branch);
        self::assertSame(str_repeat('d', 40), $branch->commit);
        $this->expectException(RuntimeException::class);
        $source->resolve(new ReleasePolicy('FRAMEWORK_6_0'));
    }

    #[DataProvider('failedResolutions')]
    public function testResolutionFailuresAreExplicit(array $refs, int $exit, string $strategy, string $message): void
    {
        $process = $this->createStub(ProcessRunner::class);
        $process->method('exec')->willReturnCallback(static function (string $command, array &$output, int &$status) use ($refs, $exit): void {
            $output = $refs;
            $status = $exit;
        });
        $source = new BundleSource($this->createStub(ClientInterface::class), new RequestFactory(), $process);
        $this->expectExceptionMessage($message);
        $source->resolve(new ReleasePolicy($strategy));
    }

    public static function failedResolutions(): array
    {
        $commit = str_repeat('a', 40);
        return [
            [[], 128, 'latest', 'Could not read bundle refs'],
            [[$commit . "\trefs/tags/v1.0.0-beta1"], 0, 'latest', 'No bundle version satisfies'],
            [[$commit . "\trefs/tags/release", $commit . "\trefs/heads/release"], 0, 'release', 'Ambiguous bundle tag and branch'],
        ];
    }
}
