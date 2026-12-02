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
use Horde\Hordectl\Output;
use Horde\Hordectl\ResourceGatewayTrait;
use Horde\Hordectl\Service\Mcp\McpTransportUnavailable;
use Horde\Hordectl\Service\ResourceGateway;
use Horde\Hordectl\TargetCapabilityTrait;
use Horde\Injector\Injector;

/**
 * Delete command: Remove a resource by type and identity.
 *
 * MCP-only. Delete is offered exclusively over the admin MCP transport.
 * If MCP is unavailable or does not advertise "<type>.delete" for the target,
 * the command reports NOT IMPLEMENTED.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Delete implements Module, ModuleUsage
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
    }

    /**
     * Handle: hordectl delete <type> <id> [--yes]
     *
     * @param array $argv Command arguments
     * @return bool True if handled or false if not this command
     */
    public function handle(array $argv = []): bool
    {
        if (count($argv) < 1 || $argv[0] !== 'delete') {
            return false;
        }

        $assumeYes = in_array('--yes', $argv, true) || in_array('-y', $argv, true);

        // Strip the command token and flags to the positional arguments.
        $positionals = array_values(array_filter(
            array_slice($argv, 1),
            static fn($a) => $a !== '' && $a[0] !== '-',
        ));

        $type = $positionals[0] ?? '';
        $id = $positionals[1] ?? '';

        if ($type === '' || $id === '') {
            $this->output->error('Usage: hordectl delete <type> <id> [--yes]');
            $this->cli->writeln('Example: hordectl delete horde.group qa-team');
            return true;
        }

        $target = $this->requireApiCapability();
        $this->gateway = $this->createResourceGatewayFromTarget($target);

        if (!$assumeYes && !$this->confirm($type, $id)) {
            $this->output->info('Aborted.');
            return true;
        }

        try {
            $this->gateway->deleteResource($type, $id);
            $this->output->ok(sprintf('Deleted %s %s', $type, $id));
        } catch (McpTransportUnavailable $e) {
            $this->cli->writeln();
            $this->output->error('NOT IMPLEMENTED');
            $this->cli->writeln($e->getMessage());
            $this->cli->writeln(
                'Delete is available only over the admin MCP transport. '
                . 'Ensure the admin API is enabled and reachable on this target.'
            );
            $this->cli->writeln();
        } catch (Exception $e) {
            $this->output->error($e->getMessage());
        }

        return true;
    }

    /**
     * Prompt for confirmation of a destructive delete.
     */
    private function confirm(string $type, string $id): bool
    {
        $answer = $this->cli->prompt(
            sprintf('Delete %s "%s"? This cannot be undone. Type "yes" to confirm:', $type, $id),
            null,
            'no',
        );

        return in_array(strtolower(trim((string) $answer)), ['y', 'yes'], true);
    }

    public function getTitle(): string
    {
        return 'delete';
    }

    public function getUsage(): string
    {
        return 'Delete a resource by type and id';
    }

    /**
     * @return array
     */
    public function getUsageDescription(): array
    {
        return [
            'Delete a resource by type and identity.',
            '',
            'Usage:',
            '  hordectl delete <type> <id>         # prompts for confirmation',
            '  hordectl delete <type> <id> --yes   # skip the prompt',
            '',
            'Examples:',
            '  hordectl delete horde.group qa-team',
            '  hordectl delete horde.user olduser --yes',
        ];
    }
}
