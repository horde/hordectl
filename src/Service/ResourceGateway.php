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

namespace Horde\Hordectl\Service;

use Horde\Hordectl\Service\Mcp\McpClient;
use Horde\Hordectl\Service\Mcp\McpTransportUnavailable;
use Throwable;
use RuntimeException;

/**
 * Resource gateway
 *
 * Prefer the admin MCP transport, fall back to the admin REST client.
 *
 * On first use the gateway probes the MCP catalog (tools/list) once and caches
 * the set of available "<type>.<operation>" tools for the process. For a given
 * resource operation it uses MCP when the catalog advertises it and the MCP
 * endpoint is reachable. Otherwise it falls back to the older
 * AdminApiClient path. Callers see a uniform result and --verbose output
 * tells which transport served a call.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class ResourceGateway
{
    /**
     * Cached set of available MCP tool names or null until probed.
     *
     * @var array<string, true>|null
     */
    private ?array $mcpTools = null;

    /**
     * Transport used by the most recent operation ('mcp' or 'rest').
     */
    private string $lastTransport = 'none';

    public function __construct(
        private readonly McpClient $mcp,
        private readonly AdminApiClient $rest,
    ) {}

    /**
     * The transport that served the most recent operation.
     */
    public function lastTransport(): string
    {
        return $this->lastTransport;
    }

    /**
     * Whether the MCP catalog advertises "<type>.<operation>" and MCP is
     * reachable. A probe failure (endpoint down, 401, old install) disables
     * MCP for the rest of the process so callers fall back cleanly.
     */
    public function mcpSupports(string $type, string $operation): bool
    {
        return isset($this->catalog()[$type . '.' . $operation]);
    }

    /**
     * List resources of a type.
     *
     * @return list<array> Resource representations.
     */
    public function listResources(string $type): array
    {
        if ($this->mcpSupports($type, 'list')) {
            try {
                $value = $this->mcp->callToolValue($type . '.list', []);
                $this->lastTransport = 'mcp';
                return $value['items'] ?? [];
            } catch (Throwable) {
                // Fall through to REST on an MCP runtime failure.
            }
        }

        $this->lastTransport = 'rest';
        return $this->restList($type);
    }

    /**
     * Get a single resource by identity.
     *
     * @return array Resource representation.
     */
    public function getResource(string $type, string $id): array
    {
        if ($this->mcpSupports($type, 'get')) {
            try {
                $value = $this->mcp->callToolValue($type . '.get', ['id' => $id]);
                $this->lastTransport = 'mcp';
                return is_array($value) ? $value : [];
            } catch (Throwable $e) {
                // A genuine "not found" should surface, not silently fall back.
                if (str_contains($e->getMessage(), 'NOT_FOUND')) {
                    throw $e;
                }
            }
        }

        $this->lastTransport = 'rest';
        return $this->restGet($type, $id);
    }

    /**
     * Delete a resource by identity. MCP-only.
     *
     * Delete is offered exclusively over the admin MCP transport.
     * There is no REST fallback.
     *
     * @throws McpTransportUnavailable When delete is not available over MCP.
     */
    public function deleteResource(string $type, string $id): void
    {
        if (!$this->mcpSupports($type, 'delete')) {
            throw new McpTransportUnavailable(
                "delete is only implemented over the MCP transport, which is "
                . "not available for {$type} on this target."
            );
        }

        $this->mcp->callToolValue($type . '.delete', ['id' => $id]);
        $this->lastTransport = 'mcp';
    }

    /**
     * Probe and cache the MCP catalog. Returns a set keyed by tool name; an
     * empty set means MCP is unavailable. Callers then use REST.
     *
     * @return array<string, true>
     */
    private function catalog(): array
    {
        if ($this->mcpTools !== null) {
            return $this->mcpTools;
        }

        $this->mcpTools = [];
        try {
            foreach ($this->mcp->listTools() as $tool) {
                if (isset($tool['name'])) {
                    $this->mcpTools[$tool['name']] = true;
                }
            }
            // TODO: This is a bit broad!
        } catch (Throwable) {
            // MCP unavailable. Leave the cache empty.
        }

        return $this->mcpTools;
    }

    /**
     * @return list<array>
     */
    private function restList(string $type): array
    {
        return match ($type) {
            'horde.group' => $this->restListGroups(),
            'horde.user' => $this->restListUsers(),
            default => throw new RuntimeException("No REST fallback for type {$type}"),
        };
    }

    private function restGet(string $type, string $id): array
    {
        return match ($type) {
            'horde.group' => $this->rest->getGroup($id)->toArray(),
            'horde.user' => ['id' => $this->rest->getUser($id)->username],
            default => throw new RuntimeException("No REST fallback for type {$type}"),
        };
    }

    /**
     * @return list<array>
     */
    private function restListGroups(): array
    {
        $page = 1;
        $out = [];
        do {
            $list = $this->rest->listGroups($page, 100);
            foreach ($list->groups as $group) {
                $out[] = $group->toArray();
            }
            $page++;
        } while ($list->hasNext);

        return $out;
    }

    /**
     * @return list<array>
     */
    private function restListUsers(): array
    {
        $page = 1;
        $out = [];
        do {
            $list = $this->rest->listUsers($page, 100);
            foreach ($list->toArray() as $user) {
                $out[] = ['id' => $user->username];
            }
            $page++;
        } while ($list->hasNext);

        return $out;
    }
}
