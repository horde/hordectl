<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\Hordectl;

use Horde\Hordectl\Service\Mcp\McpClient;
use Horde\Hordectl\Service\Mcp\McpClientFactory;

/**
 * Trait for creating an McpClient from a Target.
 *
 * Companion to AdminApiClientTrait. Use after requireApiCapability().
 *
 * @package Hordectl
 * @license http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
trait McpClientTrait
{
    /**
     * Create an McpClient from a validated Target with API capability.
     *
     * @param Target $target Validated target with API capability
     * @return McpClient Configured MCP client ready for use
     */
    protected function createMcpClientFromTarget(Target $target): McpClient
    {
        return (new McpClientFactory())->createFromTarget($target);
    }
}
