<?php

declare(strict_types=1);

namespace Mcp;

use Exception;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;

/**
 * Application-level MCP server. One handle() call processes one wire frame.
 *
 * Transports own framing and I/O. Handlers and notification emission always run
 * synchronously on the PHP thread that calls handle().
 */
final class Server
{
    private const META = '_meta';
    private const PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';
    private const CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
    private const SERVER_INFO = 'io.modelcontextprotocol/serverInfo';
    public const string LEGACY_VERSION = '2025-11-25';
    private const BUILT_IN_METHODS = ['initialize', 'server/discover', 'ping', 'tools/list', 'tools/call'];

    /** @var array<string, array{definition: array<string, mixed>, handler: callable}> */
    private array $tools = [];

    /** @var array<string, callable> */
    private array $handlers = [];

    /** Set by a legacy initialize; requests without modern _meta are accepted only after it. */
    private bool $legacyInitialized = false;

    private readonly string $protocolVersion;

    /**
     * @param object $capabilities Use public properties (for example stdClass).
     * @param string $instructions How to use the server as a whole, for the client's model; '' sends none.
     */
    public function __construct(
        private readonly string $name,
        private readonly string $version,
        private readonly object $capabilities = new stdClass(),
        private readonly string $instructions = '',
    ) {
        $this->protocolVersion = NativeProtocol::version();
    }

    /**
     * Register a custom request or notification method.
     *
     * The handler receives the raw params object, including _meta and MRTR
     * fields, an emit(method, params) closure, and the request id (null for notifications).
     *
     * @param callable(object, ?callable, int|string|null): mixed $handler
     */
    public function on(string $method, callable $handler): void
    {
        if ($method === '') {
            throw new InvalidArgumentException('Method name must not be empty');
        }
        if (in_array($method, self::BUILT_IN_METHODS, true)) {
            throw new InvalidArgumentException("Cannot override built-in method: $method");
        }
        if (isset($this->handlers[$method])) {
            throw new InvalidArgumentException("Handler already registered for: $method");
        }
        $this->handlers[$method] = $handler;
    }

    /**
     * Register a tool and its handler.
     *
     * The handler receives the raw tools/call params object, including _meta,
     * requestState and inputResponses, and an emit(method, params) closure.
     * The inputSchema must be an object (for example stdClass).
     *
     * @param callable(object, ?callable): mixed $handler
     */
    public function tool(object $definition, callable $handler): void
    {
        $fields = get_object_vars($definition);
        $name = $fields['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('Tool definition requires a non-empty string name');
        }
        if (!is_object($fields['inputSchema'] ?? null)) {
            throw new InvalidArgumentException("Tool $name requires an object inputSchema");
        }
        if (isset($this->tools[$name])) {
            throw new InvalidArgumentException("Tool already registered: $name");
        }
        // Store the JSON wire shape, not references into the host's descriptor.
        // A single round trip also rejects cycles and non-serializable values.
        $snapshot = json_decode(json_encode((object) $fields, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $this->tools[$name] = ['definition' => get_object_vars($snapshot), 'handler' => $handler];
    }

    /** @return object|null Deep copy of the registered inputSchema, or null for an unknown tool. */
    public function toolInputSchema(string $name): ?object
    {
        $schema = $this->tools[$name]['definition']['inputSchema'] ?? null;
        return is_object($schema) ? self::copy($schema) : null;
    }

    /**
     * Handle one JSON-RPC wire frame.
     *
     * @param null|callable(string $json): void $emit Receives encoded notification frames.
     * @param bool $legacyNegotiated The transport already agreed LEGACY_VERSION for this request (Streamable HTTP
     *     carries it in MCP-Protocol-Version), so requests without modern _meta need no prior initialize here.
     * @return string|null Response frame, or null when the frame is a notification.
     */
    public function handle(string $json, ?callable $emit = null, bool $legacyNegotiated = false): ?string
    {
        try {
            $frame = json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $this->error(null, -32700, 'Parse error');
        }

        if (!$frame instanceof stdClass || ($frame->jsonrpc ?? null) !== '2.0') {
            return $this->error(null, -32600, 'Invalid Request');
        }

        $hasId = property_exists($frame, 'id');
        $id = $frame->id ?? null;
        if ($hasId && !self::isValidId($id)) {
            return $this->error(null, -32600, 'Invalid Request');
        }

        // A response frame is not a request; this server keeps no pending requests.
        if (property_exists($frame, 'result') || property_exists($frame, 'error')) {
            return $hasId ? $this->error($id, -32600, 'Invalid Request') : null;
        }

        $method = $frame->method ?? null;
        if (!is_string($method) || $method === '') {
            return $this->error($hasId ? $id : null, -32600, 'Invalid Request');
        }

        $params = $frame->params ?? null;
        if ($params !== null && !($params instanceof stdClass)) {
            return $hasId ? $this->error($id, -32602, 'Invalid params: params must be an object') : null;
        }

        $params ??= new stdClass();
        $notify = $this->emitter($emit);

        if (!$hasId) {
            $handler = $this->handlers[$method] ?? null;
            if ($handler !== null) {
                try {
                    $handler($params, $notify, null);
                } catch (Throwable) {
                    // Notifications have no response channel; silence is required.
                }
            }
            return null;
        }

        $meta = $params->{self::META} ?? null;
        $modern = $meta instanceof stdClass
            && $method !== 'initialize'
            && self::hasProtocolMeta(get_object_vars($meta));

        if ($modern) {
            $requested = $meta->{self::PROTOCOL_VERSION} ?? null;
            if (!is_string($requested)) {
                return $this->error($id, -32602, 'Invalid params: missing required _meta fields', [
                    'missing' => [self::PROTOCOL_VERSION],
                ]);
            }
            if ($requested !== $this->protocolVersion) {
                return $this->error($id, -32022, 'Unsupported protocol version', [
                    'supported' => $this->supportedVersions(),
                    'requested' => $requested,
                ]);
            }
            $clientCapabilities = $meta->{self::CLIENT_CAPABILITIES} ?? null;
            if (!($clientCapabilities instanceof stdClass)) {
                return $this->error($id, -32602, 'Invalid params: missing required _meta fields', [
                    'missing' => [self::CLIENT_CAPABILITIES],
                ]);
            }
        } elseif ($method !== 'initialize'
            && ($method === 'server/discover' || !($this->legacyInitialized || $legacyNegotiated))) {
            return $this->error($id, -32602, 'Invalid params: missing required _meta fields', [
                'missing' => [self::PROTOCOL_VERSION, self::CLIENT_CAPABILITIES],
            ]);
        }

        // RMCP accepts unknown methods as CustomRequest, so validation never
        // rejects a registered extension; it only checks the frame shape.
        try {
            NativeProtocol::validateClientMessage($json);
        } catch (RpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage(), $e->data);
        } catch (Exception $e) {
            // The extension reports model violations as Exception carrying the serde diagnostic.
            return $this->error($id, -32602, 'Invalid params: ' . $e->getMessage());
        } catch (Throwable) {
            return $this->error($id, -32602, 'Invalid params');
        }

        return match ($method) {
            'initialize' => $this->initialize($id, $params),
            'server/discover' => $this->discover($id),
            // 2026-07-28 dropped ping; 2025-11-25 requires an empty result.
            'ping' => $modern ? $this->error($id, -32601, 'Method not found') : $this->result($id, new stdClass()),
            'tools/list' => $this->listTools($id, $modern),
            'tools/call' => $this->callTool($id, $params, $modern, $notify),
            default => $this->custom($id, $method, $params, $notify),
        };
    }

    private function initialize(int|string $id, stdClass $params): string
    {
        if (!is_string($params->protocolVersion ?? null) || !(($params->capabilities ?? null) instanceof stdClass)
            || !is_string($params->clientInfo->name ?? null) || !is_string($params->clientInfo->version ?? null)) {
            return $this->error($id, -32602, 'Invalid initialize parameters');
        }
        $this->legacyInitialized = true;
        return $this->result($id, [
            'protocolVersion' => self::LEGACY_VERSION,
            'capabilities' => (object) $this->capabilities(),
            'serverInfo' => ['name' => $this->name, 'version' => $this->version],
        ] + $this->guidance());
    }

    private function discover(int|string $id): string
    {
        return $this->result($id, [
            'resultType' => 'complete',
            'supportedVersions' => $this->supportedVersions(),
            'capabilities' => (object) $this->capabilities(),
            '_meta' => [self::SERVER_INFO => ['name' => $this->name, 'version' => $this->version]],
            'ttlMs' => 0,
            'cacheScope' => 'private',
        ] + $this->guidance());
    }

    /** @return array{instructions?: string} */
    private function guidance(): array
    {
        return $this->instructions === '' ? [] : ['instructions' => $this->instructions];
    }

    private function listTools(int|string $id, bool $modern): string
    {
        $result = ['tools' => array_column($this->tools, 'definition')];
        if ($modern) {
            $result = ['resultType' => 'complete'] + $result + ['ttlMs' => 0, 'cacheScope' => 'private'];
        }
        return $this->result($id, $result);
    }

    private function callTool(int|string $id, stdClass $params, bool $modern, ?callable $notify): string
    {
        $name = $params->name ?? null;
        if (!is_string($name) || $name === '') {
            return $this->error($id, -32602, 'Invalid params: missing tool name');
        }
        $arguments = $params->arguments ?? null;
        if ($arguments !== null && !($arguments instanceof stdClass)) {
            return $this->error($id, -32602, 'Invalid params: arguments must be an object');
        }
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return $this->error($id, -32602, "Unknown tool: $name");
        }

        try {
            $value = ($tool['handler'])($params, $notify);
        } catch (RpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage(), $e->data);
        } catch (Throwable) {
            // Exception messages are internal; handlers surface user-facing text via isError results.
            return $this->result($id, $this->toolResult([
                'content' => [['type' => 'text', 'text' => 'Tool execution failed']],
                'isError' => true,
            ], $modern));
        }

        return $this->result($id, $this->toolResult($value, $modern));
    }

    private function custom(int|string $id, string $method, stdClass $params, ?callable $notify): string
    {
        $handler = $this->handlers[$method] ?? null;
        if ($handler === null) {
            return $this->error($id, -32601, 'Method not found');
        }

        try {
            return $this->result($id, $handler($params, $notify, $id));
        } catch (RpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage(), $e->data);
        } catch (Throwable) {
            return $this->error($id, -32603, 'Internal error');
        }
    }

    /** @return array<string, mixed> */
    private function toolResult(mixed $value, bool $modern): array
    {
        if ($value === null) {
            $value = ['content' => []];
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        } elseif (is_string($value)) {
            $value = ['content' => [['type' => 'text', 'text' => $value]]];
        } elseif (!is_array($value)) {
            $value = ['content' => [['type' => 'text', 'text' => (string) $value]]];
        }

        if (($value['resultType'] ?? 'complete') === 'complete' && !array_key_exists('content', $value)) {
            $value['content'] = [];
        }
        if ($modern && !array_key_exists('resultType', $value)) {
            $value = ['resultType' => 'complete'] + $value;
        }
        return $value;
    }

    private function result(int|string $id, mixed $value): string
    {
        try {
            return json_encode(
                ['jsonrpc' => '2.0', 'id' => $id, 'result' => $value],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            return $this->error($id, -32603, 'Internal error');
        }
    }

    private function error(int|string|null $id, int $code, string $message, mixed $data = null): string
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /** @return array<string, mixed> */
    private function capabilities(): array
    {
        $capabilities = get_object_vars($this->capabilities);
        if ($this->tools !== [] && !array_key_exists('tools', $capabilities)) {
            $capabilities['tools'] = new stdClass();
        }
        return $capabilities;
    }

    /** @return list<string> */
    private function supportedVersions(): array
    {
        return array_values(array_unique([$this->protocolVersion, self::LEGACY_VERSION]));
    }

    /** @return callable|null */
    private function emitter(?callable $emit): ?callable
    {
        if ($emit === null) {
            return null;
        }
        return static function (string $method, object $params = new stdClass()) use ($emit): void {
            $frame = ['jsonrpc' => '2.0', 'method' => $method];
            if (get_object_vars($params) !== []) {
                $frame['params'] = $params;
            }
            $emit(json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        };
    }

    /** @param array<string, mixed> $meta */
    private static function hasProtocolMeta(array $meta): bool
    {
        foreach (array_keys($meta) as $key) {
            if (is_string($key) && str_starts_with($key, 'io.modelcontextprotocol/')) {
                return true;
            }
        }
        return false;
    }

    /** Deep-copies JSON-like data so callers cannot mutate the registry through returned values. */
    private static function copy(mixed $value): mixed
    {
        if (is_object($value)) {
            $copy = clone $value;
            foreach (get_object_vars($copy) as $key => $item) {
                $copy->{$key} = self::copy($item);
            }
            return $copy;
        }
        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }

    private static function isValidId(mixed $id): bool
    {
        return is_int($id) || is_string($id);
    }
}
