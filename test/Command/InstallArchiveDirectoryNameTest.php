<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\Hordectl\Test\Command;

use Horde\Hordectl\Service\Release\BundleInstaller;
use Horde\Hordectl\Service\Release\ProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see BundleInstaller}'s archive name prediction and the
 * defensive single-top-level-directory discovery used by extractArchive().
 *
 */
#[CoversClass(BundleInstaller::class)]
class InstallArchiveDirectoryNameTest extends TestCase
{
    private BundleInstaller $instance;

    /** Scratch directory created fresh for each test for filesystem touching cases. */
    private ?string $tmpDir = null;

    protected function setUp(): void
    {
        $this->instance = new BundleInstaller(new ProcessRunner());

    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->recursiveRemove($this->tmpDir);
        }
    }

    // ---------------------------------------------------------------
    // getArchiveDirectoryName
    // ---------------------------------------------------------------

    #[Test]
    public function testStripsLeadingVFromSemverTag(): void
    {
        // The bundle's v1.1.1RC1 tag is the exact case from issue #13.
        self::assertSame(
            'bundle-1.1.1RC1',
            $this->instance->getArchiveDirectoryName('bundle', 'v1.1.1RC1'),
        );
    }

    #[Test]
    public function testStripsLeadingVFromOtherSemverShapes(): void
    {
        self::assertSame(
            'bundle-2.0.0',
            $this->instance->getArchiveDirectoryName('bundle', 'v2.0.0'),
        );
        self::assertSame(
            'bundle-2.0.0-beta1',
            $this->instance->getArchiveDirectoryName('bundle', 'v2.0.0-beta1'),
        );
        self::assertSame(
            'bundle-10.5.0',
            $this->instance->getArchiveDirectoryName('bundle', 'v10.5.0'),
        );
    }

    #[Test]
    public function testLeavesUnprefixedTagsUntouched(): void
    {
        // The bundle's pre-RC1 tag history was unprefixed (1.0.0..1.0.3).
        // Those continue to work as before.
        self::assertSame(
            'bundle-1.0.3',
            $this->instance->getArchiveDirectoryName('bundle', '1.0.3'),
        );
    }

    #[Test]
    public function testLeavesNonVersionVTagsUntouched(): void
    {
        // Tags that happen to start with 'v' but are not semver-like
        // must NOT be stripped. GitHub does not strip them either.
        self::assertSame(
            'bundle-vendor',
            $this->instance->getArchiveDirectoryName('bundle', 'vendor'),
        );
        self::assertSame(
            'bundle-vfoo',
            $this->instance->getArchiveDirectoryName('bundle', 'vfoo'),
        );
        self::assertSame(
            'bundle-v-something',
            $this->instance->getArchiveDirectoryName('bundle', 'v-something'),
        );
    }

    #[Test]
    public function testReplacesSlashWithDash(): void
    {
        // Branch names with slashes get sanitized: GitHub's archive URL
        // for refs/heads/feat/foo extracts to bundle-feat-foo/.
        self::assertSame(
            'bundle-feat-foo',
            $this->instance->getArchiveDirectoryName('bundle', 'feat/foo'),
        );
    }

    #[Test]
    public function testSlashSanitizationAndVStrippingCompose(): void
    {
        // A hypothetical v-prefixed branch name with a slash exercises
        // both rules at once.
        self::assertSame(
            'bundle-1.0-rc',
            $this->instance->getArchiveDirectoryName('bundle', 'v1.0/rc'),
        );
    }

    // ---------------------------------------------------------------
    // findSingleTopLevelDirectory
    // ---------------------------------------------------------------

    #[Test]
    public function testFindSingleTopLevelDirectoryReturnsSoleSubdir(): void
    {
        $tmp = $this->makeTmpDir();
        mkdir($tmp . '/bundle-actually-1.2.3');

        $result = $this->instance->findSingleTopLevelDirectory($tmp);

        self::assertSame($tmp . '/bundle-actually-1.2.3', $result);
    }

    #[Test]
    public function testFindSingleTopLevelDirectoryReturnsNullForEmptyArchive(): void
    {
        $tmp = $this->makeTmpDir();

        $result = $this->instance->findSingleTopLevelDirectory($tmp);

        self::assertNull($result);
    }

    #[Test]
    public function testFindSingleTopLevelDirectoryReturnsNullForMultipleDirs(): void
    {
        // Two top-level directories is ambiguous. No guessing.
        $tmp = $this->makeTmpDir();
        mkdir($tmp . '/a');
        mkdir($tmp . '/b');

        $result = $this->instance->findSingleTopLevelDirectory($tmp);

        self::assertNull($result);
    }

    #[Test]
    public function testFindSingleTopLevelDirectoryReturnsNullForFilesAtTopLevel(): void
    {
        // A loose file at the top level breaks the single-root shape.
        $tmp = $this->makeTmpDir();
        mkdir($tmp . '/some-dir');
        file_put_contents($tmp . '/stray.txt', 'noise');

        $result = $this->instance->findSingleTopLevelDirectory($tmp);

        self::assertNull($result);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeTmpDir(): string
    {
        $this->tmpDir = sys_get_temp_dir() . '/hordectl_install_test_' . uniqid('', true);
        mkdir($this->tmpDir, 0o755, true);
        return $this->tmpDir;
    }

    private function recursiveRemove(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->recursiveRemove($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
