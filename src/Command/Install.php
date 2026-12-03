<?php

declare(strict_types=1);

namespace Horde\Hordectl\Command;

use Horde\Argv\Option;
use Horde\Argv\Parser;
use Horde\Cli\Cli as HordeCli;
use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\HordectlModuleTrait;
use Horde\Hordectl\Dependencies;
use Horde\Hordectl\Output;
use Horde\Hordectl\Service\Release\ReleaseManager;
use Horde\Hordectl\Service\Release\ReleasePolicy;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Psr\Http\Client\ClientExceptionInterface;

class Install implements Module, ModuleUsage
{
    use HordectlModuleTrait;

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
        return [
            new Option('--install-dir', ['help' => 'Directory to install Horde (required)']),
            new Option('--bundle-version', ['help' => 'latest (default), bundle version tag, release branch or commit']),
            new Option('--source', ['help' => 'Bundle GitHub URL or local git repository (default: https://github.com/horde/bundle)']),
            new Option('--stability', [
                'type' => 'choice',
                'choices' => ['stable', 'rc', 'beta', 'alpha', 'dev'],
                'help' => 'Minimum stability (default: stable)',
            ]),
        ];
    }

    public function handle(array $argv = []): bool
    {
        if (($argv[0] ?? '') !== 'install') {
            return false;
        }
        [$opts] = $this->handleCommandline($argv);
        if (empty($opts->install_dir)) {
            $this->cli->writeln($this->getUsage());
            return true;
        }
        try {
            $directory = $opts->install_dir;
            if (str_starts_with($directory, '~/')) {
                $directory = ($_SERVER['HOME'] ?? '') . substr($directory, 1);
            }
            $policy = new ReleasePolicy($opts->bundle_version ?? 'latest', $opts->stability ?? 'stable', $opts->source ?? 'https://github.com/horde/bundle');
            $this->release->install($directory, $policy, function (string $level, string $message): void {
                $this->output->{$level}($message);
            });
            $created = $this->release->registerTarget($directory);
            $this->output->ok($created ? 'Local target created and activated: ' . basename($directory) : 'Local target already exists: ' . basename($directory));
            $this->output->ok('Horde installation complete: ' . $directory);
            $this->cli->writeln('Next steps: ');
            $this->cli->writeln('  hordectl activate');
            $this->cli->writeln('  hordectl configure database');
            $this->cli->writeln('  hordectl secret generate');
        } catch (RuntimeException|InvalidArgumentException|JsonException|ClientExceptionInterface $e) {
            $this->cli->fatal('Installation failed: ' . $e->getMessage());
        }
        return true;
    }

    public function getUsage(): string
    {
        return <<<'USAGE'
            hordectl install --install-dir=<directory> [--bundle-version=<selector>] [--stability=<level>] [--source=<source>]

            Selectors: latest (default), a bundle SemVer tag, FRAMEWORK_6_0, FRAMEWORK_6_1 or a commit hash.
            Minimum stability: stable (default), rc, beta, alpha, dev.
            Branch constraints follow the selected minimum stability.
            The release policy is saved in the installed composer.json extra.hordectl key.

            Examples:
              hordectl install --install-dir=/var/www/horde
              hordectl install --install-dir=/var/www/horde --bundle-version=FRAMEWORK_6_1 --stability=dev
              hordectl install --install-dir=/var/www/horde --bundle-version=v1.1.2
              hordectl install --install-dir=/var/www/horde --source=~/php/git/horde/bundle
            USAGE;
    }

    public function getSummary(): string
    {
        return 'Install Horde and remember its coordinated-release policy.';
    }
}
