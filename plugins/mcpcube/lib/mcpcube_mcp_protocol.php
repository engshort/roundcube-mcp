<?php

declare(strict_types=1);

/**
 * A minimal JSON-RPC 2.0 / MCP tool-call dispatcher, run over the
 * "Streamable HTTP" transport in its simplest, fully spec-compliant mode:
 * every POST gets exactly one `application/json` response body and no
 * server-sent events, session IDs, or resumption. This is deliberate - every
 * MCPcube tool call is synchronous and independent (auth is a bearer token
 * re-checked on each request, see mcpcube_auth_context), so there is nothing
 * that needs a long-lived streaming session.
 */
final class mcpcube_mcp_server
{
    public const PROTOCOL_VERSION = '2025-11-25';
    public const SUPPORTED_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /** @var array<string, array{description: string, inputSchema: array, scope: ?string, handler: callable}> */
    private array $tools = [];

    /**
     * @param array<string, mixed> $inputSchema JSON Schema for the tool's arguments
     * @param string|null $scope required scope, or null if every authorized agent may call it
     * @param callable(array<string,mixed> $arguments, mcpcube_auth_context $ctx): array $handler
     *        must return an array with a `content` list per the MCP tool-result shape;
     *        may throw mcpcube_tool_error for a structured, isError:true result.
     */
    public function register_tool(string $name, string $description, array $inputSchema, ?string $scope, callable $handler, bool $readOnly = false): void
    {
        $this->tools[$name] = [
            'description' => $description,
            'inputSchema' => $inputSchema,
            'scope' => $scope,
            'handler' => $handler,
            'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => !$readOnly && !str_starts_with($name,'create_'), 'openWorldHint' => in_array($name, ['send_draft','upload_attachment','set_vacation'],true)],
        ];
    }

    /**
     * @param array<string, mixed> $request decoded JSON-RPC request
     * @return array<string, mixed>|null decoded JSON-RPC response, or null for a notification (no reply expected)
     */
    public function handle(array $request, mcpcube_auth_context $ctx): ?array
    {
        $id = array_key_exists('id', $request) ? $request['id'] : null;
        $isNotification = !array_key_exists('id', $request);
        $method = $request['method'] ?? null;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        if ($isNotification && $method === 'tools/call') return null;
        if (($request['jsonrpc'] ?? null) !== '2.0'
            || (array_key_exists('id', $request) && !is_int($id) && !is_string($id) && $id !== null)
            || !is_string($method)
        ) {
            return $isNotification ? null : self::error($id, -32600, 'Invalid Request');
        }

        try {
            $result = match ($method) {
                'initialize' => $this->handle_initialize($params),
                'notifications/initialized' => null,
                'ping' => new stdClass(),
                'tools/list' => $this->handle_tools_list(),
                'tools/call' => $this->handle_tools_call($params, $ctx),
                default => throw new mcpcube_rpc_error("Method not found: {$method}", -32601),
            };
        } catch (mcpcube_rpc_error $e) {
            return $isNotification ? null : self::error($id, $e->getCode(), $e->getMessage());
        }

        if ($isNotification || $method === 'notifications/initialized') {
            return null;
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /** @return array<string, mixed> */
    private function handle_initialize(array $params): array
    {
        $rcmail = rcmail::get_instance();
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
        $version = in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $requested
            : self::PROTOCOL_VERSION;

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => new stdClass()],
            'instructions' => mcpcube_tools::CONFIRM,
            'serverInfo' => [
                'name' => (string) $rcmail->config->get('mcpcube_server_name', 'MCPcube'),
                'version' => trim(file_get_contents(__DIR__ . '/../VERSION')),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function handle_tools_list(): array
    {
        $tools = [];
        foreach ($this->tools as $name => $tool) {
            $descriptor = [
                'name' => $name,
                'description' => $tool['description'],
                'inputSchema' => $tool['inputSchema'],
                'annotations' => $tool['annotations'],
            ];
            if ($name === 'upload_attachment') $descriptor['_meta']['openai/fileParams'] = ['file'];
            if ($tool['scope'] !== null) {
                $schemes = [['type' => 'oauth2', 'scopes' => array_values(array_unique(['mail.read', $tool['scope']]))]];
                if ($name === 'bulk_update_messages') {
                    $actions = $tool['inputSchema']['properties']->action['enum'];
                    $scopes = array_unique(array_intersect_key(mcpcube_tools::bulkScopes(),array_flip($actions)));
                    $schemes = array_values(array_map(fn($scope)=>['type'=>'oauth2','scopes'=>['mail.read',$scope]],$scopes));
                }
                $descriptor['securitySchemes'] = $schemes;
                $descriptor['_meta']['securitySchemes'] = $schemes;
            }
            $tools[] = $descriptor;
        }

        return ['tools' => $tools];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handle_tools_call(array $params, mcpcube_auth_context $ctx): array
    {
        $name = $params['name'] ?? null;
        if (array_key_exists('arguments',$params) && !is_array($params['arguments'])) {
            throw new mcpcube_rpc_error('Expected tool arguments object.', -32602);
        }
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || !isset($this->tools[$name])) {
            throw new mcpcube_rpc_error('Unknown tool: ' . (is_string($name) ? $name : json_encode($name)), -32602);
        }

        $tool = $this->tools[$name];

        if ($tool['scope'] !== null && !$ctx->has_scope($tool['scope'])) {
            return self::tool_error("This agent was not granted the '{$tool['scope']}' scope. Ask the user to re-pair with that scope enabled.");
        }

        try {
            $result = ($tool['handler'])($arguments, $ctx);
        } catch (mcpcube_tool_error $e) {
            return self::tool_error($e->getMessage());
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500,
                'type' => 'php',
                'message' => "MCPcube tool '{$name}' failed: " . get_class($e),
            ], true, false);

            return self::tool_error('The tool failed unexpectedly. Details were written to the server log.');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function tool_error(string $message): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
        ];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }

    /** Convenience for tool handlers building a plain-text MCP result. */
    public static function text_result(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    /** Convenience for tool handlers returning structured JSON as MCP text content. */
    public static function json_result(mixed $data): array
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return [
            'content' => [['type' => 'text', 'text' => $json === false ? '{}' : $json]],
            'structuredContent' => $data,
        ];
    }
}

/** Thrown by a tool handler for an expected, user-facing failure (isError:true result, not a JSON-RPC error). */
class mcpcube_tool_error extends RuntimeException
{
}

/** Internal: JSON-RPC protocol-level error (bad method, bad params shape). */
final class mcpcube_rpc_error extends RuntimeException
{
}
