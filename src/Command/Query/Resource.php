<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Hordectl\Command\Query;

use Exception;
use Horde\Argv\Parser;
use Horde\Cli\Cli as HordeCli;
use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\Dependencies;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\ResourceGatewayTrait;
use Horde\Hordectl\Service\ResourceGateway;
use Horde\Hordectl\TargetCapabilityTrait;
use RuntimeException;

/**
 * Generic query submodule for fully-qualified resource types.
 *
 * Handles any `hordectl query <type>[ <id>]` where <type> is a dotted,
 * catalog-advertised resource type (e.g. mnemo.notepad, kronolith.event).
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Resource implements Module, ModuleUsage
{
    use ModuleTrait;
    use TargetCapabilityTrait;
    use ResourceGatewayTrait;

    protected HordeCli $cli;
    protected Output $output;
    private ResourceGateway $gateway;

    public function __construct(Dependencies $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->get(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
        $this->_parser = $dependencies->get(Parser::class);
        $this->_parser->allowInterspersedArgs = false;
    }

    /**
     * Handle: hordectl query <type>[ <id>] [--verbose]
     *
     * @param array $argv Arguments (first is the resource type)
     * @return bool True if handled, false if not a fully-qualified type
     */
    public function handle(array $argv = []): bool
    {
        if (count($argv) < 1) {
            return false;
        }

        $type = $argv[0];
        // Only claim fully-qualified (dotted) types
        // Bare tokens belong to the hardwired submodules (group, user, apps, ...).
        if (!is_string($type) || !str_contains($type, '.')) {
            return false;
        }

        $verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);

        $target = $this->requireApiCapability();
        $this->gateway = $this->createResourceGatewayFromTarget($target);

        $writer = $this->dependencies->get('\Horde\Hordectl\YamlWriter');

        // Section the output under app + short resource name, e.g.
        // mnemo.notepad -> app "mnemo", resource "notepad".
        [$app, $resource] = $this->split($type);

        try {
            if (isset($argv[1]) && $argv[1] !== '' && $argv[1][0] !== '-') {
                $item = $this->gateway->getResource($type, $argv[1]);
                $writer->addResource($app, $resource, [$item]);
            } else {
                $items = $this->gateway->listResources($type);
                $writer->addResource($app, $resource, $items);
            }

            if ($verbose) {
                $this->output->info('Transport: ' . $this->gateway->lastTransport());
            }
        } catch (Exception $e) {
            $this->cli->writeln();
            $this->output->error($e->getMessage());
            $this->cli->writeln();
            $this->cli->writeln(sprintf('Unable to query %s.', $type));
            $this->cli->writeln('Please check:');
            $this->cli->writeln('  - The resource type is advertised: hordectl catalog');
            $this->cli->writeln('  - Admin API is enabled and reachable');
            $this->cli->writeln();
        }

        return true;
    }

    /**
     * Split a fully qualified type into [app, resource].
     *
     * @return array{0: string, 1: string}
     */
    private function split(string $type): array
    {
        $pos = strpos($type, '.');
        if ($pos === false) {
            return [$type, $type];
        }

        return [substr($type, 0, $pos), substr($type, $pos + 1)];
    }

    public function getTitle(): string
    {
        return '<type>';
    }

    public function getUsage(): string
    {
        return 'Query a fully qualified resource type (e.g. mnemo.notepad)';
    }
}
