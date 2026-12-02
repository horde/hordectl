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

namespace Horde\Hordectl\Service\Mcp;

use Horde\Hordectl\Service\AdminApiClientFactory;
use Horde\Hordectl\Target;
use Horde\Http\Client\Curl;
use Horde\Http\Client\Options as HttpClientOptions;
use Horde\Http\RequestFactory;
use Horde\Http\ResponseFactory;
use Horde\Http\StreamFactory;

/**
 * Factory for creating McpClient instances from Target configuration.
 *
 * Mirrors AdminApiClientFactory and reuses its admin_secret resolution
 * (configFromTarget), so both the bespoke REST client and the MCP client
 * authenticate identically.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class McpClientFactory
{
    /**
     * Create an McpClient from Target configuration.
     *
     * @param Target $target Target with API configuration
     * @return McpClient Configured MCP client
     */
    public function createFromTarget(Target $target): McpClient
    {
        $apiConfig = (new AdminApiClientFactory())->configFromTarget($target);

        $clientOptions = new HttpClientOptions([
            'timeout' => 30,
            'verifyPeer' => $target->verifySsl,
        ]);
        $responseFactory = new ResponseFactory();
        $streamFactory = new StreamFactory();
        $httpClient = new Curl($responseFactory, $streamFactory, $clientOptions);
        $requestFactory = new RequestFactory();

        return new McpClient($apiConfig, $httpClient, $requestFactory, $streamFactory);
    }
}
