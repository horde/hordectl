<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use ZipArchive;

class BundleInstaller
{
    public function __construct(private ProcessRunner $process) {}

    /**
     * Extract archive (tar.gz or zip)
     *
     * @param string $archiveFile Path to archive file
     * @param string $destinationDir Destination directory
     * @param string $archiveDirName Expected directory name in archive
     * @param bool $isZip Whether the archive is a zip file
     * @return bool True on success
     */
    public function extractArchive(
        string $archiveFile,
        string $destinationDir,
        string $archiveDirName,
        bool $isZip = false
    ): bool {
        // GitHub archives extract to {repo}-{version}/ directory
        // We need to extract and move contents up one level
        $tmpExtract = sys_get_temp_dir() . '/horde_extract_' . bin2hex(random_bytes(8));
        if (!mkdir($tmpExtract, 0o700)) {
            return false;
        }

        try {
            // Extract based on type
            if ($isZip) {
                // Use PHP's zip extension if available, fallback to unzip command
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    if ($zip->open($archiveFile) !== true) {
                        @rmdir($tmpExtract);
                        return false;
                    }
                    if (!$zip->extractTo($tmpExtract)) {
                        $zip->close();
                        @rmdir($tmpExtract);
                        return false;
                    }
                    $zip->close();
                } else {
                    // Fallback to unzip command
                    $output = [];
                    $return = 0;
                    $this->process->exec("unzip -q " . escapeshellarg($archiveFile) . " -d " . escapeshellarg($tmpExtract) . " 2>&1", $output, $return);
                    if ($return !== 0) {
                        @rmdir($tmpExtract);
                        return false;
                    }
                }
            } else {
                // tar.gz
                $output = [];
                $return = 0;
                $this->process->exec("tar -xzf " . escapeshellarg($archiveFile) . " -C " . escapeshellarg($tmpExtract) . " 2>&1", $output, $return);
                if ($return !== 0) {
                    @rmdir($tmpExtract);
                    return false;
                }
            }

            // Move contents from extracted directory to destination
            $extractedDir = $tmpExtract . '/' . $archiveDirName;
            if (!is_dir($extractedDir)) {
                // Fallback: The predicted directory name did not match what
                // the archive actually contained. This can happen when the
                // archive comes from a non-GitHub source whose naming rules
                // differ or when GitHub changes its naming convention in a
                // way the predictor does not yet model. Look for any single
                // top-level directory and use it. If the layout is not the
                // expected single tldir, give up rather than guess.
                $discovered = $this->findSingleTopLevelDirectory($tmpExtract);
                if ($discovered === null) {
                    @rmdir($tmpExtract);
                    return false;
                }
                $extractedDir = $discovered;
            }

            // Move contents into the destination. rename() is the fast
            // path when both trees share a filesystem. It falls back to a
            // recursive copy on EXDEV ("Invalid cross-device link") i.e. docker
            if (!$this->moveDirectoryContents($extractedDir, $destinationDir)) {
                return false;
            }

            // Cleanup. Anything the copy fallback left behind still needs to go.
            // NOOP in rename case.
            $this->recursiveDelete($extractedDir);
            @rmdir($tmpExtract);

            return true;
        } finally {
            if (is_dir($tmpExtract)) {
                $this->recursiveDelete($tmpExtract);
            }
        }
    }

    /**
     * Locate a single top-level directory inside an extracted archive.
     *
     * Used by {@see extractArchive()} as a fallback when the predicted
     * archive directory name does not exist. Returns the absolute path
     * to the discovered directory or `null` if the archive does not
     * have the conventional single-root-directory shape (e.g. files at
     * the top level, multiple top-level directories or an empty
     * archive).
     *
     * Pure function (filesystem-driven): does not modify the directory
     * it inspects.
     *
     * @param string $tmpExtract Path to the directory the archive was
     *                           extracted into.
     * @return string|null Absolute path to the single top-level
     *                    directory or null when the shape is not
     *                    single-root.
     */
    public function findSingleTopLevelDirectory(string $tmpExtract): ?string
    {
        $entries = scandir($tmpExtract);
        if ($entries === false) {
            return null;
        }

        $topLevelDirs = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $tmpExtract . '/' . $entry;
            if (!is_dir($path)) {
                // A file at the top level is incompatible with the
                // single-root shape we expect from a GitHub archive.
                return null;
            }
            $topLevelDirs[] = $path;
        }

        if (count($topLevelDirs) !== 1) {
            return null;
        }

        return $topLevelDirs[0];
    }

    /**
     * Move every entry from a source directory into a destination directory.
     *
     * Uses `rename()` as the fast path when the source and destination
     * share a filesystem and falls back to a recursive copy on
     * `EXDEV` ("Invalid cross-device link"). The fallback matches how
     * `mv(1)` handles the same situation: attempt rename, copy on
     * EXDEV, delete the source afterwards.
     *
     * TODO: factor out into a shared utility. `horde-installer-plugin`
     * carries a similar `Horde\Composer\RecursiveCopy` helper.
     *
     * @param string $sourceDir Directory whose entries should be moved.
     * @param string $destDir   Directory to move them into.
     *                          Must already exist.
     * @return bool True on success, false if any entry could not be
     *              moved or copied.
     */
    private function moveDirectoryContents(string $sourceDir, string $destDir): bool
    {
        $entries = scandir($sourceDir);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $sourceDir . '/' . $entry;
            $dst = $destDir . '/' . $entry;

            // Fast path: Rename inside same filesystem. Suppress the warning
            // so the EXDEV fallback stays quiet on cross-device moves.
            if (@rename($src, $dst)) {
                continue;
            }

            // Fallback: Recursive copy. The source is deleted in a
            // single pass after all entries have been copied, so
            // failures here abort before we start pruning /tmp.
            if (!$this->recursiveCopy($src, $dst)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recursively copy a file or directory.
     *
     * Regular files and symlinks are copied with `copy()` (which
     * follows symlinks
     *
     * TODO: factor out (see {@see moveDirectoryContents()}).
     *
     * @param string $source Source path (file or directory).
     * @param string $dest   Destination path.
     * @return bool True on success.
     */
    private function recursiveCopy(string $source, string $dest): bool
    {
        if (is_dir($source)) {
            if (!is_dir($dest) && !mkdir($dest, 0o755, true) && !is_dir($dest)) {
                return false;
            }
            $entries = scandir($source);
            if ($entries === false) {
                return false;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (!$this->recursiveCopy($source . '/' . $entry, $dest . '/' . $entry)) {
                    return false;
                }
            }
            return true;
        }

        return copy($source, $dest);
    }

    /**
     * Recursively delete a file or directory tree.
     *
     * Best-effort cleanup for the extract-then-move sequence in
     * {@see extractArchive()}. Errors are swallowed to prioritize
     * avoiding debris under /tmp over guaranteeing that the tree is gone.
     *
     * @param string $path Path to remove.
     */
    private function recursiveDelete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            $entries = @scandir($path);
            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $this->recursiveDelete($path . '/' . $entry);
                }
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    }

    /**
     * Get directory name from extracted archive
     *
     * GitHub archives extract to: {repo}-{ref}/
     *
     * Two rules to mirror:
     *
     *  1. The ref is sanitized: Slashes become dashes (so `feat/foo`
     *     in the URL produces `bundle-feat-foo/` on disk).
     *
     *  2. A leading 'v' is stripped from semver-like tags. GitHub keeps
     *     the 'v' in the download URL but drops it in the directory
     *     name inside the archive: `v1.1.1RC1.zip` extracts to
     *     `bundle-1.1.1RC1/`. The heuristic matches `^v\d` so that
     *     tags like `vendor-branch` (which happen to start with 'v'
     *     but are not semver tags) are NOT stripped. See issue #13.
     *
     * @param string $repo Repository name
     * @param string $version Version/ref downloaded
     * @return string Expected directory name
     */
    public function getArchiveDirectoryName(string $repo, string $version): string
    {
        $sanitizedRef = str_replace('/', '-', $version);

        if (preg_match('/^v\d/', $sanitizedRef) === 1) {
            $sanitizedRef = substr($sanitizedRef, 1);
        }

        return "{$repo}-{$sanitizedRef}";
    }

    /**
     * Copy bundle from local repository
     *
     * @param string $localPath Path to local git repository
     * @param string $installDir Destination directory
     * @param string|null $version Optional version/ref to checkout
     * @return bool True on success
     */
    public function copyLocalBundle(
        string $localPath,
        string $installDir,
        ?string $version
    ): bool {
        // git archive also handles bare repositories and linked worktrees.
        if ($version) {
            $output = [];
            $return = 0;

            // Create temporary tar file. Both paths live under
            // sys_get_temp_dir() so this rename is same-filesystem and
            // safe from EXDEV.
            $tmpFile = tempnam(sys_get_temp_dir(), 'horde_local_');
            $tarFile = $tmpFile . '.tar';
            rename($tmpFile, $tarFile);

            // Use git archive to export specific ref
            $cmd = sprintf(
                "cd %s && git archive --format=tar --output=%s %s 2>&1",
                escapeshellarg($localPath),
                escapeshellarg($tarFile),
                escapeshellarg($version)
            );
            $this->process->exec($cmd, $output, $return);

            if ($return !== 0) {
                @unlink($tarFile);
                return false;
            }

            // Extract tar to destination
            $this->process->exec("tar -xf " . escapeshellarg($tarFile) . " -C " . escapeshellarg($installDir) . " 2>&1", $output, $return);
            @unlink($tarFile);

            return $return === 0;
        }

        // Otherwise just copy files (excluding .git)
        $output = [];
        $return = 0;
        $this->process->exec("rsync -a --exclude='.git' " . escapeshellarg($localPath . '/') . " " . escapeshellarg($installDir . '/') . " 2>&1", $output, $return);

        if ($return !== 0) {
            // Fallback to cp if rsync not available
            $this->process->exec("cp -r " . escapeshellarg($localPath) . "/. " . escapeshellarg($installDir) . "/ 2>&1", $output, $return);
            // Remove .git directory if copied
            if ($return === 0 && is_dir($installDir . '/.git')) {
                $this->process->exec("rm -rf " . escapeshellarg($installDir . '/.git') . " 2>&1", $output, $return);
            }
        }

        return $return === 0;
    }

}
