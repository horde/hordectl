<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Service\Release;

use Horde\Composer\ComposerJsonFile;
use Horde\Hordectl\Service\Release\BundleInstaller;
use Horde\Hordectl\Service\Release\BundleSource;
use Horde\Hordectl\Service\Release\ComposerRunner;
use Horde\Hordectl\Service\Release\PinPlanner;
use Horde\Hordectl\Service\Release\ProcessRunner;
use Horde\Hordectl\Service\Release\ReleaseManager;
use Horde\Hordectl\Service\Release\ReleasePolicy;
use Horde\Http\RequestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use RuntimeException;

#[CoversClass(ReleaseManager::class)]
#[CoversClass(PinPlanner::class)]
#[CoversClass(ComposerRunner::class)]
#[CoversClass(BundleSource::class)]
class ReleaseLifecycleTest extends TestCase
{
    private string $dir;
    private string $repo;
    private string $install;
    private array $messages = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hordectl-lifecycle-' . bin2hex(random_bytes(6));
        $this->repo = $this->dir . '/source';
        $this->install = $this->dir . '/installation';
        mkdir($this->repo, 0o755, true);
        $manifest = [
            'name' => 'horde/release-fixture',
            'description' => 'Isolated release lifecycle fixture',
            'license' => 'MIT',
            'require' => ['php' => '^8.2', 'horde/example' => '^1.0'],
            'repositories' => [
                ['type' => 'package', 'package' => ['name' => 'horde/example', 'version' => '1.0.0', 'type' => 'metapackage']],
                ['packagist.org' => false],
            ],
        ];
        file_put_contents($this->repo . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $output = [];
        $status = 0;
        (new ProcessRunner())->exec(
            'git -C ' . escapeshellarg($this->repo) . ' init -q && git -C ' . escapeshellarg($this->repo)
            . ' add composer.json && git -C ' . escapeshellarg($this->repo)
            . ' -c user.name=Fixture -c user.email=fixture@example.invalid commit -qm fixture && git -C '
            . escapeshellarg($this->repo) . ' branch FRAMEWORK_6_1 && git -C ' . escapeshellarg($this->repo) . ' tag v1.0.0',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }

    private function manager(?ComposerRunner $composer = null): ReleaseManager
    {
        $process = new ProcessRunner();
        return new ReleaseManager(
            new BundleSource($this->createStub(ClientInterface::class), new RequestFactory(), $process),
            new BundleInstaller($process),
            $composer ?? new ComposerRunner($process),
        );
    }

    private function report(): callable
    {
        return function (string $level, string $message): void {
            $this->messages[] = $message;
        };
    }

    private function install(): ReleaseManager
    {
        $manager = $this->manager();
        $manager->install($this->install, new ReleasePolicy('FRAMEWORK_6_1', 'stable', $this->repo), $this->report());
        return $manager;
    }

    public function testInstallUpdatePinExplicitUpdateAndPinAgain(): void
    {
        $manager = $this->install();
        $manager->update($this->install, null, null, null, $this->report());
        $manager->pin($this->install, $this->report());
        $manifest = new ComposerJsonFile($this->install . '/composer.json');
        self::assertSame('1.0.0', $manifest->get('require')->{'horde/example'});
        self::assertTrue(ReleasePolicy::read($manifest)->pinned);
        $before = file_get_contents($this->install . '/composer.json');
        $beforeLock = file_get_contents($this->install . '/composer.lock');
        $backups = glob($this->install . '/.hordectl-backup-*.json');
        $manager->pin($this->install, $this->report());
        self::assertSame($before, file_get_contents($this->install . '/composer.json'));
        self::assertSame($beforeLock, file_get_contents($this->install . '/composer.lock'));
        self::assertSame($backups, glob($this->install . '/.hordectl-backup-*.json'));
        try {
            $manager->update($this->install, null, 'beta', null, $this->report(), ' --install-dir=/example');
            self::fail('A stability-only override must not bypass the hold.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('deliberately pinned', $e->getMessage());
            self::assertStringContainsString('hordectl update --install-dir=/example --bundle-version=', $e->getMessage());
            self::assertStringContainsString('Security and feature', $e->getMessage());
            self::assertStringContainsString('hordectl pin --install-dir=/example', $e->getMessage());
        }
        self::assertSame($before, file_get_contents($this->install . '/composer.json'));
        $manager->update($this->install, 'FRAMEWORK_6_1', null, null, $this->report());
        $updated = new ComposerJsonFile($this->install . '/composer.json');
        self::assertFalse(ReleasePolicy::read($updated)->pinned);
        self::assertSame('^1.0', $updated->get('require')->{'horde/example'});
        $manager->pin($this->install, $this->report());
        self::assertTrue(ReleasePolicy::read(new ComposerJsonFile($this->install . '/composer.json'))->pinned);
        self::assertSame([], glob($this->install . '/.hordectl-source-*'));
        self::assertSame([], glob($this->install . '/.hordectl-????????????????.json'));
    }

    public function testPreflightFailureLeavesActiveManifestAndLockUnchanged(): void
    {
        $this->install();
        $manifest = file_get_contents($this->install . '/composer.json');
        $lock = file_get_contents($this->install . '/composer.lock');
        $composer = $this->createStub(ComposerRunner::class);
        $composer->method('run')->willThrowException(new RuntimeException('solver failed'));
        try {
            $this->manager($composer)->update($this->install, null, null, null, $this->report());
            self::fail('Expected solver failure.');
        } catch (RuntimeException $e) {
            self::assertSame('solver failed', $e->getMessage());
        }
        self::assertSame($manifest, file_get_contents($this->install . '/composer.json'));
        self::assertSame($lock, file_get_contents($this->install . '/composer.lock'));
        self::assertSame([], glob($this->install . '/.hordectl-source-*'));
    }

    public function testConcurrentOperationIsRejected(): void
    {
        $this->install();
        $lock = fopen($this->install . '/.hordectl.lock', 'c+');
        flock($lock, LOCK_EX);
        try {
            $this->expectExceptionMessage('already running');
            $this->manager()->pin($this->install, $this->report());
        } finally {
            fclose($lock);
        }
    }

    public function testMissingDevelopmentPackageCannotBePinned(): void
    {
        $this->install();
        $manifest = new ComposerJsonFile($this->install . '/composer.json');
        $manifest->set('require-dev', (object) ['horde/missing' => '^1'])->save();
        $this->expectExceptionMessage('not installed');
        $this->manager()->pin($this->install, $this->report());
    }

    public function testFailedExplicitApplyKeepsHoldAndRecoveryFiles(): void
    {
        $manager = $this->install();
        $manager->pin($this->install, $this->report());
        $composer = new class (new ProcessRunner()) extends ComposerRunner {
            public function run(string $directory, array $arguments, ?string $manifest = null): void
            {
                if ($manifest === null) {
                    throw new RuntimeException('fixture apply failure');
                }
                parent::run($directory, $arguments, $manifest);
            }
        };
        try {
            $this->manager($composer)->update($this->install, 'FRAMEWORK_6_1', null, null, $this->report());
            self::fail('Expected apply failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsStringIgnoringCase('no rollback is claimed', $e->getMessage());
            self::assertStringContainsString('fixture apply failure', $e->getMessage());
        }
        self::assertTrue(ReleasePolicy::read(new ComposerJsonFile($this->install . '/composer.json'))->pinned);
        self::assertNotEmpty(glob($this->install . '/.hordectl-backup-*.json'));
        self::assertNotEmpty(glob($this->install . '/.hordectl-backup-*.lock'));
    }

    public function testConcurrentManifestEditIsNotOverwritten(): void
    {
        $this->install();
        $composer = new class (new ProcessRunner()) extends ComposerRunner {
            public function run(string $directory, array $arguments, ?string $manifest = null): void
            {
                parent::run($directory, $arguments, $manifest);
                if ($arguments[0] === 'update') {
                    $active = new ComposerJsonFile($directory . '/composer.json');
                    $active->set('description', 'concurrent administrator edit')->save();
                }
            }
        };
        try {
            $this->manager($composer)->update($this->install, null, null, null, $this->report());
            self::fail('Expected concurrent edit rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('changed during planning', $e->getMessage());
        }
        self::assertSame('concurrent administrator edit', (new ComposerJsonFile($this->install . '/composer.json'))->get('description'));
        self::assertSame([], glob($this->install . '/.hordectl-backup-*.json'));
    }

    #[DataProvider('developmentPins')]
    public function testDevelopmentPinsRequireImmutableNamedBranch(string $version, string $reference, bool $valid): void
    {
        mkdir($this->install . '/vendor/composer', 0o755, true);
        $package = [
            'name' => 'horde/example',
            'version' => $version,
            'source' => ['type' => 'git', 'reference' => $reference],
        ];
        file_put_contents($this->install . '/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
        file_put_contents($this->install . '/composer.lock', json_encode(['packages' => [$package]]));
        $inventory = new \Horde\Composer\InstalledPackageSet($this->install . '/vendor/composer/installed.json', $this->install . '/composer.lock');
        if (!$valid) {
            $this->expectExceptionMessage('Cannot express an immutable development pin');
        }
        $result = (new PinPlanner())->plan('{"require":{"horde/example":"^1 || dev-FRAMEWORK_6_1","php":"^8.2"}}', $inventory);
        $manifest = new ComposerJsonFile('test', $result);
        self::assertSame('dev-FRAMEWORK_6_1#' . str_repeat('a', 40), $manifest->get('require')->{'horde/example'});
        self::assertSame('^8.2', $manifest->get('require')->php);
        self::assertTrue(ReleasePolicy::read($manifest)->pinned);
    }

    public static function developmentPins(): array
    {
        return [
            ['dev-FRAMEWORK_6_1', str_repeat('a', 40), true],
            ['dev-FRAMEWORK_6_1', '', false],
            ['6.x-dev', str_repeat('a', 40), false],
        ];
    }

    public function testTargetRegistrationPreservesExistingTargetAndSelection(): void
    {
        mkdir($this->install);
        $config = new \Horde\Hordectl\ConfigManager($this->dir . '/hordectl.php');
        $manager = $this->manager();
        self::assertTrue($manager->registerTarget($this->install, $config));
        self::assertSame('installation', $config->get('current-target'));
        self::assertSame($this->install, $config->get('targets')['installation']['horde_install_dir']);
        self::assertFalse($manager->registerTarget($this->install, $config));
    }

    public function testRelativeInstallDirectoryAndLocalSourceArePersistedAbsolutely(): void
    {
        $cwd = getcwd();
        try {
            chdir($this->dir);
            $this->manager()->install('installation', new ReleasePolicy('FRAMEWORK_6_1', 'stable', './source'), $this->report());
            $manifest = new ComposerJsonFile($this->install . '/composer.json');
            self::assertSame($this->repo, ReleasePolicy::read($manifest)->source);
            $this->manager()->update('installation', null, null, null, $this->report());
            self::assertFileExists($this->install . '/composer.lock');
        } finally {
            chdir($cwd);
        }
    }

    public function testLockEditDuringSourceFetchIsNotOverwritten(): void
    {
        $this->install();
        $source = new class ($this->createStub(ClientInterface::class), new RequestFactory(), new ProcessRunner(), $this->install) extends BundleSource {
            public function __construct(ClientInterface $client, RequestFactory $factory, ProcessRunner $process, private string $installation)
            {
                parent::__construct($client, $factory, $process);
            }

            public function manifest(\Horde\Hordectl\Service\Release\ResolvedBundle $bundle): string
            {
                file_put_contents($this->installation . '/composer.lock', "\n", FILE_APPEND);
                return parent::manifest($bundle);
            }
        };
        $lock = file_get_contents($this->install . '/composer.lock') . "\n";
        $manager = new ReleaseManager($source, new BundleInstaller(new ProcessRunner()), new ComposerRunner(new ProcessRunner()));
        try {
            $manager->update($this->install, null, null, null, $this->report());
            self::fail('Expected concurrent lock edit rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('changed during planning', $e->getMessage());
        }
        self::assertSame($lock, file_get_contents($this->install . '/composer.lock'));
        self::assertSame([], glob($this->install . '/.hordectl-backup-*.json'));
    }

    public function testWorktreeExportUsesRequestedRefInsteadOfDirtyFiles(): void
    {
        $worktree = $this->dir . '/worktree';
        $output = [];
        $status = 0;
        $process = new ProcessRunner();
        $process->exec('git -C ' . escapeshellarg($this->repo) . ' worktree add --detach ' . escapeshellarg($worktree) . ' v1.0.0', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        file_put_contents($worktree . '/composer.json', '{"description":"uncommitted change"}');
        mkdir($this->install);
        self::assertTrue((new BundleInstaller($process))->copyLocalBundle($worktree, $this->install, 'v1.0.0'));
        self::assertSame('horde/release-fixture', (new ComposerJsonFile($this->install . '/composer.json'))->get('name'));
    }

    public function testComposerAcceptsImmutableDevelopmentPinWithoutChangingPackages(): void
    {
        $file = new ComposerJsonFile($this->repo . '/composer.json');
        $repositories = $file->get('repositories');
        $repositories[0]->package->version = 'dev-FRAMEWORK_6_1';
        $repositories[0]->package->source = (object) [
            'type' => 'git',
            'url' => 'https://example.invalid/fixture',
            'reference' => str_repeat('a', 40),
        ];
        $file->set('repositories', $repositories)
            ->set('require', (object) ['horde/example' => 'dev-FRAMEWORK_6_1'])
            ->setMinimumStability('dev')->save();
        $output = [];
        $status = 0;
        (new ProcessRunner())->exec(
            'git -C ' . escapeshellarg($this->repo) . ' -c user.name=Fixture -c user.email=fixture@example.invalid commit -am development'
            . ' && git -C ' . escapeshellarg($this->repo) . ' branch -f FRAMEWORK_6_1 HEAD',
            $output,
            $status,
        );
        self::assertSame(0, $status, implode("\n", $output));
        $manager = $this->manager();
        $manager->install($this->install, new ReleasePolicy('FRAMEWORK_6_1', 'dev', $this->repo), $this->report());
        $before = json_decode(file_get_contents($this->install . '/composer.lock'), true)['packages'];
        $manager->pin($this->install, $this->report());
        self::assertSame(
            'dev-FRAMEWORK_6_1#' . str_repeat('a', 40),
            (new ComposerJsonFile($this->install . '/composer.json'))->get('require')->{'horde/example'},
        );
        self::assertSame($before, json_decode(file_get_contents($this->install . '/composer.lock'), true)['packages']);
    }

    public function testConcurrentApplyEditIsNotOverwrittenWhenClearingHold(): void
    {
        $manager = $this->install();
        $manager->pin($this->install, $this->report());
        $composer = new class (new ProcessRunner()) extends ComposerRunner {
            public function run(string $directory, array $arguments, ?string $manifest = null): void
            {
                parent::run($directory, $arguments, $manifest);
                if ($manifest === null) {
                    (new ComposerJsonFile($directory . '/composer.json'))->set('description', 'concurrent apply edit')->save();
                }
            }
        };
        try {
            $this->manager($composer)->update($this->install, 'FRAMEWORK_6_1', null, null, $this->report());
            self::fail('Expected concurrent apply edit rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('pin hold was not cleared', $e->getMessage());
        }
        $manifest = new ComposerJsonFile($this->install . '/composer.json');
        self::assertSame('concurrent apply edit', $manifest->get('description'));
        self::assertTrue(ReleasePolicy::read($manifest)->pinned);
    }
}
