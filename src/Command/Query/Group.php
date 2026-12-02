<?php

namespace Horde\Hordectl\Command\Query;

use Exception;
use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Argv\Parser;
use Horde\Cli\Cli as HordeCli;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\ResourceGatewayTrait;
use Horde\Hordectl\Service\ResourceGateway;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;
use RuntimeException;

/**
 * Query command module for Horde Group
 */
class Group implements Module, ModuleUsage
{
    use ModuleTrait;
    use TargetCapabilityTrait;
    use ResourceGatewayTrait;

    protected HordeCli $cli;
    protected Output $output;
    private ResourceGateway $gateway;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->getInstance(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->_parser = $dependencies->getInstance(Parser::class);
        // We stop parsing after the first positional
        $this->_parser->allowInterspersedArgs = false;
    }

    /**
     * Decide if this module handles the commandline
     *
     * Usage:
     *   hordectl query group              - Export all groups
     *   hordectl query group <groupname>  - Export specific group
     *
     * Prefers the admin MCP transport (horde.group tools) and falls back to
     * the admin REST client when MCP is unavailable. The YAML output
     * is identical on both transports.
     *
     * @params array $globalOpts  Commandline Options already parsed by previous levels
     * @params array $argv        The arguments for the parser to digest
     */
    public function handle(array $argv = [])
    {
        // Do not act on empty argv
        if (count($argv) < 1) {
            return false;
        }
        if ($argv[0] != 'group') {
            return false;
        }

        $verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);

        // Check target capability and build the resource gateway
        $target = $this->requireApiCapability();
        $this->gateway = $this->createResourceGatewayFromTarget($target);

        $writer = $this->dependencies->getInstance('\Horde\Hordectl\YamlWriter');

        try {
            // Check if a specific group name/ID was provided
            if (isset($argv[1]) && !empty($argv[1]) && $argv[1][0] !== '-') {
                $identifier = $argv[1];
                $group = $this->gateway->getResource('horde.group', $identifier);
                $writer->addResource('builtin', 'group', [$group]);
            } else {
                $allGroups = $this->gateway->listResources('horde.group');
                $writer->addResource('builtin', 'group', $allGroups);
            }

            if ($verbose) {
                $this->output->info('Transport: ' . $this->gateway->lastTransport());
            }
        } catch (RuntimeException $e) {
            $this->emitApiFailure($e);
            return true;
        } catch (Exception $e) {
            $this->emitApiFailure($e);
            return true;
        }

        return true;
    }

    /**
     * Print the shared "unable to query via REST API" block.
     *
     * Mirrors the shape used by Query\Apps, Query\Permission and
     * Query\Registry. Consistent output helps admins diagnose config
     * issues regardless of which subcommand tripped the failure.
     */
    private function emitApiFailure(Exception $e): void
    {
        $this->cli->writeln();
        $this->output->error($e->getMessage());
        $this->cli->writeln();
        $this->cli->writeln('Unable to query groups via REST API.');
        $this->cli->writeln('Please check:');
        $this->cli->writeln('  - Admin API is enabled in Horde conf.php');
        $this->cli->writeln('  - admin_secret is configured in hordectl.php or Horde conf.php');
        $this->cli->writeln('  - Horde endpoint is accessible: ' . ($this->getEndpoint() ?? 'not configured'));
        $this->cli->writeln();
    }

    /**
     * Get configured endpoint for error messages
     *
     * @return string|null
     */
    private function getEndpoint(): ?string
    {
        try {
            $configManager = new \Horde\Hordectl\ConfigManager();
            return $configManager->get('admin_api')['endpoint'] ?? null;
        } catch (Exception $e) {
            return null;
        }
    }
}
