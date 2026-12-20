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
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\HasModulesTrait;
use Horde\Hordectl\Output;
use Horde\Injector\Injector;
use Horde\Argv\Parser;
use Horde\Cli\Cli as HordeCli;

/**
 * Configure command module - setup and configure Horde subsystems
 *
 * This command provides subcommands for configuring various Horde subsystems
 * like database, authentication, preferences, etc.
 *
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */
class Configure implements Module, ModuleUsage
{
    use ModuleTrait;
    use HasModulesTrait;

    protected HordeCli $cli;
    protected Output $output;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->_parser = $dependencies->get(Parser::class);
        // We stop parsing after the first positional
        $this->_parser->allowInterspersedArgs = false;
        $this->_initModules(
            $dependencies,
            '\Horde\Hordectl\Command\Configure',
            dirname(__FILE__) . '/Configure',
            ['ConfigureHelperTrait']
        );
    }

    public function getBaseOptions(): array
    {
        return [];
    }

    /**
     * Decide if this module handles the commandline
     *
     * @param array $argv The arguments for the parser to digest
     * @return bool True if command was handled
     */
    public function handle(array $argv = []): bool
    {
        // Do not act on empty argv
        if (count($argv) < 1) {
            return false;
        }

        if ($argv[0] === 'config' && !in_array($argv[1] ?? null, [
            'auth',
            'database',
            'groups',
            'ldap',
            'permissions',
            'session',
            'sessionhandler',
            'tokens',
        ], true)) {
            return false;
        }
        if (in_array($argv[1] ?? null, [
            'get',
            'schema',
            'validate',
            'set',
            'apply',
            'patch',
            'activate',
        ], true)) {
            return false;
        }
        if ($argv[0] !== 'configure' && $argv[0] !== 'config') {
            return false;
        }

        // Remove 'configure' from argv
        array_shift($argv);

        // If no subcommand, show usage
        if (empty($argv)) {
            $this->showUsage();
            return true;
        }

        // Try to delegate to submodules
        $handled = false;
        [$myArgs, $moduleArgs] = $this->handleCommandline($argv);
        foreach ($this->listModules() as $module) {
            $handled |= $module->handle($moduleArgs);
        }

        // If no submodule handled it, show usage
        if (!$handled) {
            $this->cli->writeln();
            $this->output->error("Unknown configure subcommand: {$argv[0]}");
            $this->cli->writeln();
            $this->showUsage();
        }

        return true;
    }

    /**
     * Show usage information for the configure command
     */
    protected function showUsage(): void
    {
        $this->cli->writeln();
        $this->cli->writeln('Usage: hordectl configure SUBCOMMAND [OPTIONS]');
        $this->cli->writeln('       hordectl config SUBCOMMAND [OPTIONS]  (alias)');
        $this->cli->writeln();
        $this->cli->writeln('Configure Horde subsystems and settings.');
        $this->cli->writeln();
        $this->cli->writeln($this->cli->yellow('Note: Configure commands require a local target with filesystem access.'));
        $this->cli->writeln('      Remote targets cannot be configured via hordectl.');
        $this->cli->writeln();
        $this->cli->writeln('Available subcommands:');
        $this->cli->writeln();
        $this->cli->writeln('Schema-driven configuration (MCP):');
        $this->cli->writeln('  get --app APP                   Read the current configuration');
        $this->cli->writeln('  schema --app APP                Read the configuration schema');
        $this->cli->writeln('  validate --app APP --file FILE  Validate JSON or YAML configuration');
        $this->cli->writeln('  set PATH VALUE --app APP        Set one JSON Pointer path');
        $this->cli->writeln('  apply --app APP --file FILE     Apply JSON/YAML Patch operations');
        $this->cli->writeln('  patch --app APP --file FILE     Alias for apply');
        $this->cli->writeln('  activate --app APP [--force]    Activate application configuration');
        $this->cli->writeln('  --app APP                       Application name (default: horde)');
        $this->cli->writeln('  --op add|replace|remove         Operation for set (default: replace)');
        $this->cli->writeln('  config                          Alias for configure');
        $this->cli->writeln();

        $subcommands = $this->listModules();
        if (empty($subcommands)) {
            $this->cli->writeln('  (No subcommands available yet)');
        } else {
            foreach ($subcommands as $class => $module) {
                $name = strtolower(basename(str_replace('\\', '/', $class)));
                $description = $this->getSubcommandDescription($name);
                $this->cli->writeln('  ' . str_pad($name, 15) . ' ' . $description);
            }
        }

        $this->cli->writeln();
        $this->cli->writeln('Run \'hordectl configure SUBCOMMAND --help\' for more information on a subcommand.');
        $this->cli->writeln();
    }

    /**
     * Return detailed parent-command help for the help command.
     *
     * @return list<string>
     */
    public function getUsageDescription(): array
    {
        return [
            'Usage: hordectl configure SUBCOMMAND [OPTIONS]',
            '       hordectl config SUBCOMMAND [OPTIONS]  (alias)',
            '',
            'Schema-driven configuration (MCP):',
            '  get --app APP                   Read the current configuration',
            '  schema --app APP                Read the configuration schema',
            '  validate --app APP --file FILE  Validate JSON configuration',
            '  set PATH VALUE --app APP        Set one JSON Pointer path',
            '  set PATH --file FILE --app APP  Set a complete JSON/YAML tree',
            '  apply --app APP --file FILE     Apply JSON Patch operations',
            '  patch --app APP --file FILE     Alias for apply',
            '  activate --app APP [--force]    Activate application configuration',
            '  --app APP                       Application name (default: horde)',
            '  --op add|replace|remove         Operation for set (default: replace)',
            '',
            'Native local configuration:',
            '  database, auth, groups, ldap, permissions, session, sessionhandler, tokens',
        ];
    }

    /**
     * Get description for a subcommand
     *
     * @param string $name Subcommand name
     * @return string Description
     */
    protected function getSubcommandDescription(string $name): string
    {
        $descriptions = [
            'database' => 'Configure database connection settings',
            'auth' => 'Configure authentication backend',
            'mailer' => 'Configure mail transport settings',
            'prefs' => 'Configure preferences backend',
            'cache' => 'Configure caching backend',
            'sessionhandler' => 'Configure session handler and storage',
            'ldap' => 'Configure LDAP connection and settings',
            'groups' => 'Configure groups backend and management',
            'permissions' => 'Configure permissions system',
            'tokens' => 'Configure authentication tokens',
        ];

        return $descriptions[$name] ?? '';
    }
}
