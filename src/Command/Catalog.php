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

namespace Horde\Hordectl\Command;

use Exception;
use Horde\Cli\Cli as HordeCli;
use Horde\Cli\Modular\Module;
use Horde\Cli\Modular\ModuleUsage;
use Horde\Hordectl\HordectlModuleTrait as ModuleTrait;
use Horde\Hordectl\McpClientTrait;
use Horde\Hordectl\Output;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;

/**
 * Catalog command: List the resource tools the admin MCP endpoint exposes.
 *
 * Contacts the admin MCP transport (POST /api/v1/admin/mcp) and performs the
 * handshake and tools/list, then renders the catalog.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Catalog implements Module, ModuleUsage
{
    use ModuleTrait;
    use TargetCapabilityTrait;
    use McpClientTrait;

    protected HordeCli $cli;
    protected Output $output;

    public function __construct(Injector $dependencies)
    {
        $this->dependencies = $dependencies;
        $this->cli = $dependencies->getInstance(HordeCli::class);
        $this->output = $dependencies->createOutput($this->cli);
    }

    /**
     * Handle: hordectl catalog [--json]
     *
     * @param array $argv Command arguments
     * @return bool True if handled or false if not this command
     */
    public function handle(array $argv = []): bool
    {
        if (count($argv) < 1 || $argv[0] !== 'catalog') {
            return false;
        }

        $asJson = in_array('--json', $argv, true);

        $target = $this->requireApiCapability();
        $client = $this->createMcpClientFromTarget($target);

        try {
            $tools = $client->listTools();

            if ($asJson) {
                $this->cli->writeln(
                    json_encode(
                        ['tools' => $tools],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    )
                );
                return true;
            }

            if ($tools === []) {
                $this->cli->writeln();
                $this->output->warn('No resource tools are exposed by the MCP endpoint.');
                $this->cli->writeln();
                return true;
            }

            $writer = $this->dependencies->get(\Horde\Hordectl\YamlWriter::class);

            $rows = [];
            foreach ($tools as $tool) {
                $rows[] = [
                    'name' => $tool['name'] ?? '(unnamed)',
                    'description' => $tool['description'] ?? '',
                    'hasInputSchema' => isset($tool['inputSchema']),
                ];
            }

            $writer->addResource('mcp', 'tool', $rows);
            $this->cli->writeln($writer->dump());

            return true;
        } catch (Exception $e) {
            $this->cli->writeln();
            $this->output->error($e->getMessage());
            $this->cli->writeln();
            $this->cli->writeln('Unable to list the MCP catalog.');
            $this->cli->writeln('Please check:');
            $this->cli->writeln('  - Admin API is enabled in Horde conf.php');
            $this->cli->writeln('  - admin_secret is configured (hordectl.php or Horde conf.php)');
            $this->cli->writeln('  - The MCP endpoint is reachable: ' . $client->endpointUrl());
            $this->cli->writeln();

            return true;
        }
    }

    public function getTitle(): string
    {
        return 'catalog';
    }

    public function getUsage(): string
    {
        return 'List resource tools exposed by the admin MCP endpoint';
    }

    /**
     * @return array
     */
    public function getUsageDescription(): array
    {
        return [
            'List the resource tools exposed by the admin MCP endpoint.',
            '',
            'Performs the MCP handshake and tools/list against',
            'POST /api/v1/admin/mcp and renders the catalog.',
            '',
            'Usage:',
            '  hordectl catalog           # List tools (YAML)',
            '  hordectl catalog --json    # List tools (raw JSON)',
            '',
            'Requirements:',
            '  - Horde admin API enabled (admin_api.enabled = true)',
            '  - admin_secret configured',
            '  - Horde endpoint accessible',
        ];
    }
}
