<?php

declare(strict_types=1);

namespace Horde\Hordectl;

use Horde\Argv\Option;
use Horde\Argv\Parser;
use Horde\Cli\Cli as HordeCli;
use Horde\Hordectl\Service\Release\ReleaseManager;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Psr\Http\Client\ClientExceptionInterface;

trait ReleaseCommandTrait
{
    use HordectlModuleTrait;
    use TargetCapabilityTrait;

    protected HordeCli $cli;
    protected Output $output;
    private ReleaseManager $release;

    public function __construct(Dependencies $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->_parser = $dependencies->get(Parser::class);
        $this->_parser->allowInterspersedArgs = false;
        $this->release = $dependencies->get(ReleaseManager::class);
    }

    public function getBaseOptions(): array
    {
        $options = [new Option('--install-dir', ['help' => 'Bundle directory (default: selected local target)'])];
        if ($this->getPositionalArgs()[0] === 'update') {
            $options[] = new Option('--bundle-version', ['help' => '"latest", bundle tag, release branch or commit. This unlocks a previous pin.']);
            $options[] = new Option('--source', ['help' => 'Bundle GitHub URL or local git repository (default: saved source)']);
            $options[] = new Option('--stability', [
                'type' => 'choice',
                'choices' => ['stable', 'rc', 'beta', 'alpha', 'dev'],
                'help' => 'Minimum stability (default: saved policy or stable)',
            ]);
        }
        return $options;
    }

    public function handle(array $argv = []): bool
    {
        $operation = $this->getPositionalArgs()[0];
        if (($argv[0] ?? '') !== $operation) {
            return false;
        }
        [$opts] = $this->handleCommandline($argv);
        try {
            $directory = $opts->install_dir ?? $this->requireFilesystemCapability()->hordeInstallDir;
            if (!is_string($directory) || $directory === '') {
                throw new RuntimeException('The local target has no installation directory.');
            }
            if (str_starts_with($directory, '~/')) {
                $directory = ($_SERVER['HOME'] ?? '') . substr($directory, 1);
            }
            $report = function (string $level, string $message): void {
                $this->output->{$level}($message);
            };
            if ($operation === 'pin') {
                $this->release->pin($directory, $report);
            } else {
                $this->release->update(
                    $directory,
                    $opts->bundle_version ?? null,
                    $opts->stability ?? null,
                    $opts->source ?? null,
                    $report,
                    ' --install-dir=' . escapeshellarg($directory),
                );
                $this->output->ok('Update completed. Verify the installation before running hordectl pin.');
            }
        } catch (RuntimeException|InvalidArgumentException|JsonException|ClientExceptionInterface $e) {
            $this->cli->fatal($e->getMessage());
        }
        return true;
    }

    public function getUsage(): string
    {
        $operation = $this->getPositionalArgs()[0];
        return "hordectl $operation [--install-dir=<directory>]"
            . ($operation === 'update' ? ' [--bundle-version=<selector>] [--stability=<level>] [--source=<source>]' : '');
    }
}
