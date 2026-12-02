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

use Horde\Hordectl\Service\AdminApiConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/**
 * Minimal MCP (Model Context Protocol) client over HTTP/JSON-RPC 2.0.
 *
 * Transport only:
 *
 * Performs the MCP handshake, lists tools and calls
 * tools against a Horde admin MCP endpoint (POST {base}/api/v1/admin/mcp).
 * Authenticates using the admin_secret Bearer token.
 *
 * Kept inside hordectl for now.
 * Intended to be extracted into a dedicated MCP client library later.
 *
 * @category Horde
 * @package  Hordectl
 * @author   Ralf Lang <ralf.lang@ralf-lang.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class McpClient
{
    /**
     * MCP protocol version advertised by this client.
     */
    private const PROTOCOL_VERSION = '2025-11-25';

    /**
     * Monotonic JSON-RPC request id.
     */
    private int $id = 0;

    /**
     * @param AdminApiConfig          $config         Endpoint & admin_secret
     * @param ClientInterface         $httpClient     PSR-18 HTTP client
     * @param RequestFactoryInterface $requestFactory PSR-17 request factory
     * @param StreamFactoryInterface  $streamFactory  PSR-17 stream factory
     */
    public function __construct(
        private readonly AdminApiConfig $config,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * Perform the MCP initialize handshake.
     *
     * @return array The server's initialize result (protocolVersion,
     *               capabilities, serverInfo).
     */
    public function initialize(): array
    {
        return $this->rpc('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'hordectl', 'version' => '6'],
        ]);
    }

    /**
     * List the tools the endpoint exposes.
     *
     * @return list<array> Tool descriptors (name, description, inputSchema).
     */
    public function listTools(): array
    {
        $result = $this->rpc('tools/list', (object) []);

        return $result['tools'] ?? [];
    }

    /**
     * Call a tool by name.
     *
     * @param string $name      Tool name, e.g. "horde.group.list".
     * @param array  $arguments Tool arguments.
     *
     * @return array The tools/call result payload (content, isError).
     */
    public function callTool(string $name, array $arguments = []): array
    {
        return $this->rpc('tools/call', [
            'name' => $name,
            'arguments' => $arguments === [] ? (object) [] : $arguments,
        ]);
    }

    /**
     * Call a tool and return its decoded result value.
     *
     * Unwraps the MCP content envelope:
     *
     * The first text block is JSON-decoded
     * into the resource representation the server returned. A tool execution
     * error (isError:true) is raised as a RuntimeException carrying the
     * server's message (which includes the normalized [CODE] prefix).
     *
     * @param string $name      Tool name, e.g. "horde.group.list".
     * @param array  $arguments Tool arguments.
     *
     * @return mixed Decoded result value (typically an array).
     */
    public function callToolValue(string $name, array $arguments = []): mixed
    {
        $result = $this->callTool($name, $arguments);

        $text = $result['content'][0]['text'] ?? null;

        if (!empty($result['isError'])) {
            throw new RuntimeException(
                is_string($text) && $text !== '' ? $text : "MCP tool {$name} reported an error."
            );
        }

        if (!is_string($text)) {
            return null;
        }

        $decoded = json_decode($text, true);

        return $decoded ?? $text;
    }

    /**
     * The MCP endpoint URL.
     */
    public function endpointUrl(): string
    {
        return $this->config->getApiBaseUrl() . '/admin/mcp';
    }

    /**
     * Issue a single JSON-RPC request and return its "result".
     *
     * @param string       $method JSON-RPC method.
     * @param array|object $params JSON-RPC params.
     *
     * @return array Decoded "result" payload.
     * @throws RuntimeException On transport failure or a JSON-RPC error.
     */
    private function rpc(string $method, array|object $params): array
    {
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => ++$this->id,
            'method' => $method,
            'params' => $params,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $request = $this->requestFactory->createRequest('POST', $this->endpointUrl())
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . $this->config->adminSecret)
            ->withBody($this->streamFactory->createStream($payload));

        $response = $this->httpClient->sendRequest($request);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status === 401) {
            throw new RuntimeException(
                'MCP endpoint rejected the admin_secret (HTTP 401) at ' . $this->endpointUrl()
            );
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException(
                "MCP endpoint returned a non-JSON or unexpected response (HTTP {$status})."
            );
        }

        if (isset($decoded['error'])) {
            $error = $decoded['error'];
            $code = $error['code'] ?? 'unknown';
            $message = $error['message'] ?? 'Unknown MCP error';
            throw new RuntimeException("MCP error {$code}: {$message}");
        }

        if (!array_key_exists('result', $decoded) || !is_array($decoded['result'])) {
            throw new RuntimeException('MCP response contained no result payload.');
        }

        return $decoded['result'];
    }
}
