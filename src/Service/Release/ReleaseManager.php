<?php

declare(strict_types=1);

namespace Horde\Hordectl\Service\Release;

use Horde\Composer\ComposerJsonFile;
use Horde\Composer\InstalledPackageSet;
use Horde\Hordectl\ConfigManager;
use Horde\Hordectl\Exception\TargetNotFoundException;
use Horde\Hordectl\Target;
use Horde\Hordectl\TargetResolver;
use Horde\Hordectl\TargetType;
use RuntimeException;
use stdClass;

class ReleaseManager
{
    public function registerTarget(string $directory, ?ConfigManager $config = null): bool
    {
        $directory = $this->directory($directory);
        $config ??= new ConfigManager();
        $resolver = new TargetResolver();
        $name = basename(rtrim($directory, '/'));
        try {
            $resolver->getTarget($config, $name);
            return false;
        } catch (TargetNotFoundException $e) {
            $target = new Target(
                name: $name,
                type: TargetType::Local,
                hordeBase: null,
                hordeInstallDir: $directory,
                endpoint: null,
                adminSecret: null,
                verifySsl: true,
                description: 'Auto-created by install command',
                autoDetected: false,
                fromEnv: false,
            );
            $resolver->saveTarget($config, $target);
            $resolver->setCurrentTarget($config, $name);
            return true;
        }
    }

    public function __construct(
        private readonly BundleSource $source,
        private readonly BundleInstaller $installer,
        private readonly ComposerRunner $composer,
    ) {}

    public function install(string $directory, ReleasePolicy $policy, callable $report): void
    {
        if (file_exists($directory) && (!is_dir($directory) || array_diff(scandir($directory), ['.', '..']))) {
            throw new RuntimeException('Install directory already exists and is not empty: ' . $directory);
        }
        if (!is_dir($directory) && !mkdir($directory, 0o755, true)) {
            throw new RuntimeException('Cannot create install directory: ' . $directory);
        }
        $directory = $this->directory($directory);
        $this->operation($directory, function () use ($directory, $policy, $report): void {
            $resolved = $this->source->resolve($policy);
            if ($resolved->source['type'] === 'local') {
                $policy = new ReleasePolicy($policy->strategy, $policy->stability, $resolved->source['path'], $policy->pinned);
            }
            $report('info', "Installing {$policy->strategy}: {$resolved->ref} ({$resolved->commit})");
            if ($resolved->source['type'] === 'local') {
                if (!$this->installer->copyLocalBundle($resolved->source['path'], $directory, $resolved->commit)) {
                    throw new RuntimeException('Could not export the resolved local bundle.');
                }
            } else {
                $archive = tempnam(sys_get_temp_dir(), 'hordectl-bundle-');
                if ($archive === false) {
                    throw new RuntimeException('Cannot create bundle download file.');
                }
                try {
                    if (!$this->source->downloadFile($this->source->buildDownloadUrl($resolved->source, $resolved->commit), $archive)
                        || !$this->installer->extractArchive($archive, $directory, $this->installer->getArchiveDirectoryName($resolved->source['repo'], $resolved->commit), true)) {
                        throw new RuntimeException('Could not download or extract the resolved bundle.');
                    }
                } finally {
                    unlink($archive);
                }
            }
            $file = $directory . '/composer.json';
            $original = $this->read($file);
            $planned = (new ManifestPlanner())->plan($original, $original, $policy, $resolved->branch ? $resolved->ref : null);
            $mode = fileperms($file) & 0o777;
            $this->write($file, $planned, $mode);
            $effective = new ComposerJsonFile($file);
            $report('info', 'Minimum stability: policy=' . $policy->stability . ', effective=' . $effective->get('minimum-stability', 'stable'));
            if (is_file($directory . '/composer.lock')) {
                $before = new ComposerJsonFile($file, $original);
                $changed = false;
                foreach (['require', 'require-dev', 'minimum-stability', 'prefer-stable'] as $field) {
                    $changed = $changed || $before->get($field) != $effective->get($field);
                }
                $arguments = ['update', '--no-install', '--no-plugins', '--no-scripts'];
                if (!$changed) {
                    $arguments[] = '--lock';
                }
                $this->composer->run($directory, $arguments);
            }
            $report('info', 'Running composer install...');
            $this->composer->run($directory, ['install']);
        });
    }

    public function update(string $directory, ?string $strategy, ?string $stability, ?string $source, callable $report, string $location = ''): void
    {
        $directory = $this->directory($directory);
        $this->operation($directory, function () use ($directory, $strategy, $stability, $source, $report, $location): void {
            $active = $this->read($directory . '/composer.json');
            $lockPath = $directory . '/composer.lock';
            $activeLock = is_file($lockPath) ? $this->read($lockPath) : null;
            $manifest = new ComposerJsonFile('active composer.json', $active);
            $policy = ReleasePolicy::read($manifest, $strategy, $stability, $source);
            if ($policy->pinned && $strategy === null) {
                throw new RuntimeException(
                    "This installation has been deliberately pinned to specific installed versions.\nNo update was performed.\n\n"
                    . "Pinning freezes package requirements to installed versions. Together with composer.lock,\n"
                    . "it prevents ordinary updates from moving this installation forward. Security and feature\n"
                    . "releases must be reviewed and applied deliberately. Direct Composer commands bypass this hold.\n\n"
                    . "To request an update using the saved release strategy, run:\n  hordectl update$location --bundle-version=" . escapeshellarg($policy->strategy)
                    . "\nTo change strategy, specify another release branch, tag or latest.\n\n"
                    . "After updating and verifying the installation, freeze the new versions with:\n  hordectl pin$location"
                );
            }
            if (!isset($manifest->get('extra')->hordectl)) {
                $report('warn', 'No saved release policy: using latest/stable defaults unless overridden; latest can cross framework release lines.');
            }
            $resolved = $this->source->resolve($policy);
            if ($resolved->source['type'] === 'local') {
                $policy = new ReleasePolicy($policy->strategy, $policy->stability, $resolved->source['path'], $policy->pinned);
            }
            $report('info', "Strategy {$policy->strategy}; resolved {$resolved->ref} ({$resolved->commit})");
            $sourceDir = $directory . '/.hordectl-source-' . bin2hex(random_bytes(8));
            if (!mkdir($sourceDir, 0o700)) {
                throw new RuntimeException('Cannot create bundle manifest staging directory.');
            }
            try {
                $this->write($sourceDir . '/composer.json', $this->source->manifest($resolved));
                $published = $this->read($sourceDir . '/composer.json');
                $planned = (new ManifestPlanner())->plan($active, $published, $policy, $resolved->branch ? $resolved->ref : null);
                $sourceManifest = new ComposerJsonFile('bundle composer.json', $published);
                $packages = [];
                foreach (['require', 'require-dev'] as $section) {
                    foreach ($sourceManifest->get($section, new stdClass()) as $name => $constraint) {
                        if (str_contains($name, '/')) {
                            $packages[] = $name;
                        }
                    }
                }
                $this->describe($active, $planned, $report);
                if ($policy->pinned) {
                    $report('warn', 'Explicit update authorized: replacing pinned requirements with the selected release policy.');
                }
                $arguments = $packages ? ['update', '--with-all-dependencies', ...array_unique($packages)] : ['update', '--lock'];
                $this->apply($directory, $active, $planned, $arguments, false, $report, $activeLock);
            } finally {
                if (is_file($sourceDir . '/composer.json')) {
                    unlink($sourceDir . '/composer.json');
                }
                rmdir($sourceDir);
            }
        });
    }

    public function pin(string $directory, callable $report): void
    {
        $directory = $this->directory($directory);
        $this->operation($directory, function () use ($directory, $report): void {
            $active = $this->read($directory . '/composer.json');
            $activeLock = $this->read($directory . '/composer.lock');
            $manifest = new ComposerJsonFile('active composer.json', $active);
            $config = $manifest->get('config', new stdClass());
            $vendor = $config->{'vendor-dir'} ?? 'vendor';
            if (!is_string($vendor)) {
                throw new RuntimeException('Invalid config.vendor-dir.');
            }
            $vendor = str_starts_with($vendor, '/') ? $vendor : $directory . '/' . $vendor;
            $inventory = new InstalledPackageSet($vendor . '/composer/installed.json', $directory . '/composer.lock');
            $planned = (new PinPlanner())->plan($active, $inventory);
            $this->describe($active, $planned, $report);
            if ($active !== $planned) {
                $this->apply($directory, $active, $planned, ['update', '--lock'], true, $report, $activeLock);
            }
            $report('ok', 'Installation deliberately pinned. Keep composer.json and composer.lock together. Security updates require an explicit release selector.');
        });
    }

    private function apply(string $directory, string $active, string $planned, array $arguments, bool $pin, callable $report, ?string $lock): void
    {
        $lockPath = $directory . '/composer.lock';
        $id = bin2hex(random_bytes(8));
        $stage = $directory . '/.hordectl-' . $id . '.json';
        $stageLock = substr($stage, 0, -5) . '.lock';
        $backup = $directory . '/.hordectl-backup-' . $id;
        $wasPinned = ReleasePolicy::read(new ComposerJsonFile('active', $active))->pinned;
        try {
            $candidate = new ComposerJsonFile('planned', $planned);
            if ($wasPinned && !$pin) {
                ReleasePolicy::read($candidate)->write($candidate, true);
            }
            $this->write($stage, $candidate . "\n");
            if ($lock !== null) {
                $this->write($stageLock, $pin ? $candidate->refreshLock($lock) : $lock);
            }
            $this->composer->run($directory, ['validate', '--no-check-publish', '--no-check-lock', '--no-plugins', '--no-scripts'], $stage);
            if ($pin) {
                $this->composer->run($directory, ['install', '--dry-run', '--no-plugins', '--no-scripts'], $stage);
            } else {
                $this->composer->run($directory, [...$arguments, '--no-install', '--no-plugins', '--no-scripts'], $stage);
            }
            $candidateLock = $this->read($stageLock);
            if ($pin) {
                $old = json_decode($lock ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                $new = json_decode($candidateLock, true, 512, JSON_THROW_ON_ERROR);
                foreach (['packages', 'packages-dev'] as $section) {
                    if (($old[$section] ?? []) !== ($new[$section] ?? [])) {
                        throw new RuntimeException('Pinning would change locked package metadata. No changes were applied.');
                    }
                }
            }
            if ($this->read($directory . '/composer.json') !== $active
                || (is_file($lockPath) ? $this->read($lockPath) : null) !== $lock) {
                throw new RuntimeException('Installation manifest or lock changed during planning. Retry after resolving concurrent edits.');
            }
            $this->write($backup . '.json', $active);
            if ($lock !== null) {
                $this->write($backup . '.lock', $lock);
            }
            $report('info', 'Recovery manifest: ' . $backup . '.json');
            try {
                if (!chmod($stage, fileperms($directory . '/composer.json') & 0o777)
                    || !chmod($stageLock, is_file($lockPath) ? fileperms($lockPath) & 0o777 : 0o644)) {
                    throw new RuntimeException('Cannot preserve manifest and lock permissions.');
                }
                if (!rename($stage, $directory . '/composer.json') || !rename($stageLock, $lockPath)) {
                    throw new RuntimeException('Cannot replace manifest and lock.');
                }
                if (!$pin) {
                    $this->composer->run($directory, ['install']);
                    if ($wasPinned) {
                        if ($this->read($directory . '/composer.json') !== $candidate . "\n"
                            || $this->read($lockPath) !== $candidateLock) {
                            throw new RuntimeException('Manifest or lock changed during installation. The pin hold was not cleared.');
                        }
                        $final = new ComposerJsonFile('planned', $planned);
                        $this->write($stage, $planned, fileperms($directory . '/composer.json') & 0o777);
                        $this->write($stageLock, $final->refreshLock($this->read($lockPath)), fileperms($lockPath) & 0o777);
                        if (!rename($stage, $directory . '/composer.json') || !rename($stageLock, $lockPath)) {
                            throw new RuntimeException('Cannot finalize the successful update policy.');
                        }
                    }
                }
            } catch (RuntimeException $e) {
                throw new RuntimeException(
                    'Apply failed. Files, installed packages or hook side effects may have changed. No rollback is claimed. '
                    . 'Recover from ' . $backup . '.json' . ($lock !== null ? ' and ' . $backup . '.lock' : '')
                    . ' and run composer install after reviewing the failure. ' . $e->getMessage(),
                    0,
                    $e,
                );
            }
        } finally {
            foreach ([$stage, $stageLock] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function operation(string $directory, callable $operation): void
    {
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('Installation directory is missing or not writable: ' . $directory);
        }

        $lock = fopen($directory . '/.hordectl.lock', 'c+');
        if ($lock === false) {
            throw new RuntimeException('Cannot open installation operation lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another hordectl installation operation is already running.');
            }
            $operation();
        } finally {
            fclose($lock);
        }
    }

    private function directory(string $directory): string
    {
        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Installation directory does not exist: ' . $directory);
        }
        return $resolved;
    }

    private function read(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Cannot read ' . $path);
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }
        return $contents;
    }

    private function write(string $path, string $contents, int $mode = 0o600): void
    {
        if (file_put_contents($path, $contents) !== strlen($contents) || !chmod($path, $mode)) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    }

    private function describe(string $active, string $planned, callable $report): void
    {
        $before = new ComposerJsonFile('active', $active);
        $after = new ComposerJsonFile('planned', $planned);
        foreach (['require', 'require-dev'] as $section) {
            foreach ($after->get($section, new stdClass()) as $name => $constraint) {
                $old = $before->get($section)->{$name} ?? '(not required)';
                $report($old === $constraint ? 'info' : 'warn', "$section $name: $old -> $constraint");
            }
        }
        $policy = ReleasePolicy::read($after);
        $report('info', 'Minimum stability: policy=' . $policy->stability . ', effective=' . $after->get('minimum-stability', 'stable'));
    }
}
