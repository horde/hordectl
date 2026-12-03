<?php

declare(strict_types=1);

namespace Horde\Hordectl\Test\Service\Release;

use Horde\Hordectl\Service\Release\BundleInstaller;
use Horde\Hordectl\Service\Release\BundleSource;
use Horde\Hordectl\Service\Release\ComposerRunner;
use Horde\Hordectl\Service\Release\ProcessRunner;
use Horde\Http\RequestFactory;
use Horde\Http\ResponseFactory;
use Horde\Http\StreamFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

#[CoversClass(BundleInstaller::class)]
#[CoversClass(BundleSource::class)]
#[CoversClass(ComposerRunner::class)]
class ExtractedInstallTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hordectl-release-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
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

    private function source(string $body = '[]', int $status = 200, ?ProcessRunner $process = null): BundleSource
    {
        $response = (new ResponseFactory())->createResponse($status)
            ->withBody((new StreamFactory())->createStream($body));
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn($response);
        return new BundleSource($http, new RequestFactory(), $process ?? new ProcessRunner());
    }

    public function testSourceParsingAndDownloadUrl(): void
    {
        $source = $this->source();
        $parsed = $source->parseSourceUrl('https://github.com/horde/bundle.git/');
        self::assertSame(['type' => 'github', 'user' => 'horde', 'repo' => 'bundle'], $parsed);
        self::assertSame('https://github.com/horde/bundle/archive/FRAMEWORK_6_1.zip', $source->buildDownloadUrl($parsed, 'FRAMEWORK_6_1'));
        self::assertSame(['type' => 'local', 'path' => $this->dir], $source->parseSourceUrl($this->dir));
        self::assertNull($source->parseSourceUrl('https://example.org/bundle'));
        self::assertNull($source->parseSourceUrl($this->dir . '/missing'));
        $this->expectException(RuntimeException::class);
        $source->buildDownloadUrl(['type' => 'local'], 'v1.0.0');
    }

    public function testDownloadWritesSuccessfulBodyOnly(): void
    {
        $path = $this->dir . '/archive';
        self::assertTrue($this->source('archive')->downloadFile('https://example.org/archive', $path));
        self::assertSame('archive', file_get_contents($path));
        try {
            $this->source('error', 404)->downloadFile('https://example.org/archive', $path);
            self::fail('Expected HTTP failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('HTTP 404', $e->getMessage());
        }
        self::assertSame('archive', file_get_contents($path));
    }

    public function testTransportFailureIsReportedByExtractedApi(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willThrowException(new RuntimeException('network unavailable'));
        $source = new BundleSource($http, new RequestFactory(), new ProcessRunner());
        try {
            $this->expectExceptionMessage('network unavailable');
            $source->downloadFile('https://example.org/archive', $this->dir . '/archive');
        } finally {
            self::assertFileDoesNotExist($this->dir . '/archive');
        }
    }

    public function testRemoteManifestUsesImmutableRef(): void
    {
        $commit = str_repeat('a', 40);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->with(self::callback(
            fn($request): bool => str_ends_with((string) $request->getUri(), '?ref=' . $commit)
                && $request->getHeaderLine('Accept') === 'application/vnd.github.raw+json',
        ))->willReturn((new ResponseFactory())->createResponse(200)->withBody((new StreamFactory())->createStream('{"require":{}}')));
        $source = new BundleSource($http, new RequestFactory(), new ProcessRunner());
        $bundle = new \Horde\Hordectl\Service\Release\ResolvedBundle(['type' => 'github', 'user' => 'horde', 'repo' => 'bundle'], 'FRAMEWORK_6_1', $commit, true);
        self::assertSame('{"require":{}}', $source->manifest($bundle));
    }

    public function testRemoteManifestFailureIncludesHttpStatus(): void
    {
        $bundle = new \Horde\Hordectl\Service\Release\ResolvedBundle(['type' => 'github', 'user' => 'horde', 'repo' => 'bundle'], 'FRAMEWORK_6_1', str_repeat('a', 40), true);
        $this->expectExceptionMessage('HTTP 403');
        $this->source('rate limited', 403)->manifest($bundle);
    }

    public function testRemoteManifestUsesGithubToken(): void
    {
        $original = getenv('GITHUB_TOKEN');
        putenv('GITHUB_TOKEN=hordectl-ci-fixture-token');
        try {
            $http = $this->createMock(ClientInterface::class);
            $http->expects(self::once())->method('sendRequest')->with(self::callback(
                fn(RequestInterface $request): bool => $request->getHeaderLine('Authorization') === 'Bearer hordectl-ci-fixture-token',
            ))->willReturn((new ResponseFactory())->createResponse(200)->withBody((new StreamFactory())->createStream('{}')));
            $source = new BundleSource($http, new RequestFactory(), new ProcessRunner());
            $bundle = new \Horde\Hordectl\Service\Release\ResolvedBundle(['type' => 'github', 'user' => 'horde', 'repo' => 'bundle'], 'FRAMEWORK_6_1', str_repeat('a', 40), true);
            self::assertSame('{}', $source->manifest($bundle));
        } finally {
            putenv($original === false ? 'GITHUB_TOKEN' : 'GITHUB_TOKEN=' . $original);
        }
    }

    public function testZipExtractionDiscoversUnexpectedRootAndMovesContents(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ZipArchive is required for archive fixtures');
        }
        $zip = new ZipArchive();
        $path = $this->dir . '/bundle.zip';
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('unexpected/composer.json', '{"name":"horde/bundle"}');
        $zip->addFromString('unexpected/sub/file', 'nested');
        $zip->close();
        mkdir($this->dir . '/destination');
        $installer = new BundleInstaller(new ProcessRunner());
        self::assertTrue($installer->extractArchive($path, $this->dir . '/destination', 'expected', true));
        self::assertSame('nested', file_get_contents($this->dir . '/destination/sub/file'));
    }

    public function testFailedLocalCopyAndComposerProcess(): void
    {
        $process = $this->createStub(ProcessRunner::class);
        $process->method('exec')->willReturnCallback(function (string $command, array &$output, int &$status): void {
            $output = ['process failed'];
            $status = 1;
        });
        self::assertFalse((new BundleInstaller($process))->copyLocalBundle($this->dir, $this->dir . '/out', null));
        $composer = new ComposerRunner($process);
        $this->expectExceptionMessage('process failed');
        $composer->run($this->dir, ['install']);
    }

    public function testTarExtractionAndCopyFallbackMergeNestedDirectories(): void
    {
        mkdir($this->dir . '/root/nested', 0o755, true);
        file_put_contents($this->dir . '/root/nested/file', 'new');
        $process = new ProcessRunner();
        $output = [];
        $status = 0;
        $process->exec('tar -czf ' . escapeshellarg($this->dir . '/bundle.tgz') . ' -C ' . escapeshellarg($this->dir) . ' root', $output, $status);
        self::assertSame(0, $status);
        mkdir($this->dir . '/dest/nested', 0o755, true);
        file_put_contents($this->dir . '/dest/nested/existing', 'old');
        self::assertTrue((new BundleInstaller($process))->extractArchive($this->dir . '/bundle.tgz', $this->dir . '/dest', 'root'));
        self::assertSame('new', file_get_contents($this->dir . '/dest/nested/file'));
        self::assertSame('old', file_get_contents($this->dir . '/dest/nested/existing'));
    }

    public function testInvalidArchivesFail(): void
    {
        $process = $this->createStub(ProcessRunner::class);
        $process->method('exec')->willReturnCallback(function (string $command, array &$output, int &$status): void {
            $status = 1;
        });
        file_put_contents($this->dir . '/invalid', 'not an archive');
        $installer = new BundleInstaller($process);
        self::assertFalse($installer->extractArchive($this->dir . '/invalid', $this->dir, 'root'));
        if (class_exists(ZipArchive::class)) {
            self::assertFalse($installer->extractArchive($this->dir . '/invalid', $this->dir, 'root', true));
        }
    }

    public function testLocalCopyAndGitExport(): void
    {
        mkdir($this->dir . '/source');
        mkdir($this->dir . '/dest');
        file_put_contents($this->dir . '/source/composer.json', '{}');
        self::assertTrue((new BundleInstaller(new ProcessRunner()))->copyLocalBundle($this->dir . '/source', $this->dir . '/dest', null));
        self::assertFileExists($this->dir . '/dest/composer.json');
        mkdir($this->dir . '/source/.git');
        $process = $this->createMock(ProcessRunner::class);
        $process->expects(self::exactly(2))->method('exec')->willReturnCallback(
            function (string $command, array &$output, int &$status): void {
                self::assertTrue(str_contains($command, 'git archive') || str_contains($command, 'tar -xf'));
                $status = 0;
            }
        );
        self::assertTrue((new BundleInstaller($process))->copyLocalBundle($this->dir . '/source', $this->dir . '/dest', 'FRAMEWORK_6_1'));
    }

    public function testComposerSuccessAndMissingExecutable(): void
    {
        $process = $this->createMock(ProcessRunner::class);
        $process->expects(self::once())->method('exec')->willReturnCallback(
            function (string $command, array &$output, int &$status): void {
                self::assertStringContainsString(escapeshellarg($this->dir), $command);
                self::assertStringContainsString("'install'", $command);
                $status = 0;
            }
        );
        (new ComposerRunner($process))->run($this->dir, ['install']);
        $missing = new class ($process) extends ComposerRunner {
            public function findComposerBinary(): ?string
            {
                return null;
            }
        };
        $this->expectExceptionMessage('Composer not found');
        $missing->run($this->dir, ['install']);
    }
}
