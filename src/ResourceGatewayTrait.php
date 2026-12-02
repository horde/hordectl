<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 */

namespace Horde\Hordectl;

use Horde\Hordectl\Service\ResourceGateway;

/**
 * Trait for creating a ResourceGateway (MCP-preferred, REST-fallback) from a
 * validated Target.
 *
 * @package Hordectl
 * @license http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
trait ResourceGatewayTrait
{
    use AdminApiClientTrait;
    use McpClientTrait;

    /**
     * Build a ResourceGateway from a validated Target with API capability.
     *
     * @param Target $target Validated target with API capability
     * @return ResourceGateway
     */
    protected function createResourceGatewayFromTarget(Target $target): ResourceGateway
    {
        return new ResourceGateway(
            $this->createMcpClientFromTarget($target),
            $this->createApiClientFromTarget($target),
        );
    }
}
