<?php

declare(strict_types=1);

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\Hordectl\Command;

use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\ConfigManager;
use Horde\Hordectl\ConfigHelper;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\McpClientTrait;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;
use Horde\Argv\Parser;
use RuntimeException;
use Horde\Cli\Cli as HordeCli;

/**
 * Activate Horde installation
 *
 * Copies default configuration files from vendor/horde/horde/config
 * to var/config/horde to initialize the installation base app.
 *
 * When adding a target --app, tries to talk to the Admin MCP API to write a default conf.php file for that app.
 * You can then use the configure command to modify either the horde base config or the individual app's config.
 *
 * Usage:
 *   hordectl activate           # Copy conf.php.dist to conf.php
 *   hordectl activate --force   # Overwrite existing conf.php
 *
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */
class Activate implements Module, ModuleUsage
{
    use ModuleTrait;
    use TargetCapabilityTrait;
    use McpClientTrait;

    protected HordeCli $cli;
    protected Output $output;
    private ConfigManager $configManager;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->configManager = $dependencies->get(ConfigManager::class);
        $this->_parser = $dependencies->get(Parser::class);
        $this->_parser->allowInterspersedArgs = false;
    }

    public function getBaseOptions(): array
    {
        return [
            new \Horde\Argv\Option(
                '--force',
                [
                    'action' => 'store_true',
                    'help' => 'Overwrite existing conf.php',
                ]
            ),
            new \Horde\Argv\Option(
                '--app',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Application to activate (default: horde)',
                ]
            ),
            new \Horde\Argv\Option(
                '--mcp',
                [
                    'action' => 'store_true',
                    'help' => 'Activate through the target admin MCP API (implied by --app)',
                ]
            ),
            new \Horde\Argv\Option(
                '--server-name',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Server hostname to write to the Horde configuration',
                ]
            ),
            new \Horde\Argv\Option(
                '--cookie-domain',
                [
                    'action' => 'store',
                    'type' => 'string',
                    'help' => 'Cookie domain to write to the Horde configuration',
                ]
            ),
        ];
    }

    /**
     * Handle the activate command
     *
     * @param array $argv Command arguments
     * @return bool True if handled
     */
    public function handle(array $argv = []): bool
    {
        // Check if this is our command
        if (empty($argv) || $argv[0] !== 'activate') {
            return false;
        }

        [$opts, $args] = $this->handleCommandline($argv);

        try {
            if (($opts->mcp ?? false)
                || (($opts->app ?? null) !== null && $opts->app !== 'horde')) {
                return $this->handleMcp($opts);
            }

            // Check target capability
            $target = $this->requireFilesystemCapability();

            // Get installation directory from target
            $installDir = $target->hordeInstallDir;
            if (!$installDir) {
                $this->cli->fatal("Target '{$target->name}' has no installation directory configured.");
            }

            // Paths
            $sourceDir = $installDir . '/vendor/horde/horde/config';
            $targetDir = $installDir . '/var/config/horde';
            $sourceFile = $sourceDir . '/conf.php.dist';
            $targetFile = $targetDir . '/conf.php';

            // Check if source file exists
            if (!file_exists($sourceFile)) {
                $this->cli->fatal("Source configuration not found: $sourceFile\nIs this a valid Horde installation?");
            }

            // Check if target already exists
            if (file_exists($targetFile) && !($opts->force ?? false)) {
                $this->output->warn("Configuration already exists: $targetFile");
                $this->cli->writeln('Use --force to overwrite.');
                return true;
            }

            // Create target directory if needed
            if (!is_dir($targetDir)) {
                if (!mkdir($targetDir, 0o755, true)) {
                    $this->cli->fatal("Failed to create directory: $targetDir");
                }
                $this->output->ok("Created directory: $targetDir");
            }

            // Backup existing configuration before overwriting
            if (($opts->force ?? false) && file_exists($targetFile)) {
                $backupFile = $targetDir . '/conf.bak.php';
                if (!copy($targetFile, $backupFile)) {
                    $this->cli->fatal("Failed to create configuration file backup: $backupFile");
                }
            }

            // Copy conf.php.dist to conf.php
            if (!copy($sourceFile, $targetFile)) {
                $this->cli->fatal("Failed to write configuration file: $targetFile");
            }

	    // Set permissions
	    // TODO: When overwriting an existing file we should probably preserve pre-existing mode?
            chmod($targetFile, 0o600);

            $this->cli->writeln();
            $this->output->ok('Configuration file written');
            $this->cli->writeln("  Created: $targetFile");
            $this->cli->writeln("  Source: $sourceFile");

            // Trigger the installer plugin to link configs
            $this->cli->writeln();
            $this->output->info('Linking configuration to vendor directories...');

            $composerBin = $this->findComposerBinary($installDir);
            if ($composerBin) {
                chdir($installDir);
                $output = [];
                $return = 0;
                exec("$composerBin horde:reconfigure 2>&1", $output, $return);

                if ($return === 0) {
                    $this->output->ok('Configuration linked successfully');
                } else {
                    $this->output->warn('Could not run composer horde:reconfigure');
                    $this->cli->writeln('You may need to run it manually:');
                    $this->cli->writeln("  cd $installDir && composer horde:reconfigure");
                }

                $serverName = $opts->server_name ?? $this->endpointHost($target->endpoint);
                $cookieDomain = $opts->cookie_domain
                    ?? (is_string($serverName) && str_contains($serverName, '.') ? $serverName : '');
                if ($serverName !== null || $opts->cookie_domain !== null) {
                    $config = new ConfigHelper('horde', $installDir);
                    if ($serverName !== null) {
                        $config->setValue('server.name', $serverName);
                    }
                    if ($opts->cookie_domain !== null || $serverName !== null) {
                        $config->setValue('cookie.domain', $cookieDomain);
                    }
                    $config->save(backup: false);
                    $this->output->ok('Server and cookie configuration applied');
                }
            } else {
                $this->output->warn('Composer not found');
                $this->cli->writeln('Configuration created but not linked to vendor directories.');
                $this->cli->writeln('Run manually:');
                $this->cli->writeln("  cd $installDir && composer horde:reconfigure");
            }

            $this->cli->writeln();
            $this->output->ok('Horde installation activated!');
            $this->cli->writeln();
            $this->cli->writeln("  Configuration file created: $targetFile");
            $this->cli->writeln("  Source: $sourceFile");
            $this->cli->writeln();
            $this->cli->writeln('Next steps:');
            $this->cli->writeln('  1. Configure database:');
            $this->cli->writeln('     hordectl configure database');
            $this->cli->writeln();
            $this->cli->writeln('  2. Configure session handler:');
            $this->cli->writeln('     hordectl configure sessionhandler');
            $this->cli->writeln('     Set the cookie domain for the deployment host.');
            $this->cli->writeln();
            $this->cli->writeln('  3. Run database migrations:');
            $this->cli->writeln('     ./vendor/bin/horde-db-migrate');
            $this->cli->writeln();

            return true;
        } catch (RuntimeException $e) {
            $this->cli->fatal($e->getMessage());
            return false;
        }
    }

    private function handleMcp(object $opts): bool
    {
        $target = $this->requireApiCapability();
        $client = $this->createMcpClientFromTarget($target);
        $result = $client->callToolValue('horde.config.activate', [
            'app' => (string) ($opts->app ?? 'horde'),
            'force' => (bool) ($opts->force ?? false),
        ]);
        $this->output->ok('Application configuration activated through MCP');
        $this->cli->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return true;
    }

    private function endpointHost(?string $endpoint): ?string
    {
        if ($endpoint === null || $endpoint === '') {
            return null;
        }
        $host = parse_url($endpoint, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : null;
    }

    public function getUsage(): string
    {
        return 'activate [--app=APP] [--force] [--mcp] [--server-name=HOST] [--cookie-domain=DOMAIN]

Activate a Horde installation or application configuration.

Without --mcp, this command initializes the local Horde base configuration.
For an application other than horde, --app automatically uses the target MCP
API. --mcp can also be used explicitly.

Note: This command requires a local target with filesystem access.
      Remote targets cannot be activated via hordectl.

OPTIONS
    --force
        Overwrite existing conf.php if it already exists

    --app=APP
        Application to activate when using --mcp

    --mcp
        Use the target admin MCP API instead of local filesystem access

    --server-name=HOST
        Set the server hostname in the generated Horde configuration

    --cookie-domain=DOMAIN
        Set the session cookie domain in the generated Horde configuration

EXAMPLES
    # Activate fresh installation
    hordectl activate

    # Overwrite existing configuration
    hordectl activate --force
    hordectl activate --mcp --app=nag
';
    }

    public function getSummary(): string
    {
        return 'Activate Horde installation by copying default configuration (local only)';
    }

    /**
     * Find composer binary
     *
     * @param string $installDir Installation directory
     * @return string|null Path to composer binary or null if not found
     */
    private function findComposerBinary(string $installDir): ?string
    {
        // Check common locations
        $candidates = [
            $installDir . '/vendor/bin/composer',
            '/usr/local/bin/composer',
            '/usr/bin/composer',
        ];

        // Also check for composer.phar
        if (file_exists($installDir . '/composer.phar')) {
            $candidates[] = 'php ' . $installDir . '/composer.phar';
        }

        foreach ($candidates as $candidate) {
            if (strpos($candidate, 'php ') === 0) {
                // For php composer.phar, just check if the phar exists
                $pharPath = substr($candidate, 4);
                if (file_exists($pharPath)) {
                    return $candidate;
                }
            } elseif (is_executable($candidate)) {
                return $candidate;
            }
        }

        // Try to find in PATH
        $which = trim((string) shell_exec('which composer 2>/dev/null'));
        if ($which && is_executable($which)) {
            return $which;
        }

        return null;
    }
}
