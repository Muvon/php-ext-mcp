<?php

declare(strict_types=1);

namespace Mcp;

use JsonException;
use RuntimeException;
use stdClass;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;

/**
 * Sessionless Streamable HTTP endpoint for modern requests and, with a Server, 2025-11-25 clients.
 * No global or per-client HTTP state.
 */
final readonly class HttpServer
{
    /** @param list<string> $origins Exact allowed browser origins; default denies every Origin. */
    public function __construct(
        private Server|Gateway $app,
        private array $origins = [],
        private string $path = '/mcp',
    ) {
    }

    public function __invoke(Request $request, Response $response): void
    {
        $started = false;
        $disconnected = false;
        $write = static function (string $event) use ($response, &$started, &$disconnected): void {
            if ($disconnected) {
                throw new RuntimeException('Downstream disconnected');
            }
            if (!$started) {
                $response->header('Content-Type', 'text/event-stream');
                $response->header('Cache-Control', 'no-store');
                $response->header('X-Accel-Buffering', 'no');
                $started = true;
            }
            if (!$response->isWritable() || !$response->write($event)) {
                $disconnected = true;
                throw new RuntimeException('Downstream disconnected');
            }
        };
        try {
            [$status, $body] = $this->exchange(
                $request->server['request_method'], $request->server['request_uri'],
                $request->header ?? [], $request->getContent() ?: '', $write,
            );
        } catch (Throwable $e) {
            if ($disconnected) {
                return;
            }
            throw $e;
        }
        if (!$response->isWritable()) {
            return;
        }
        if (!$started) {
            $response->status($status);
            if ($status === 405) {
                $response->header('Allow', 'POST');
            }
            if ($body !== '') {
                $response->header('Content-Type', 'application/json');
            }
        }
        $response->end($body);
    }

    /**
     * @param callable(string):void $write Starts a 200 SSE response on the first event.
     * @return array{int, string} HTTP status and remaining body (empty after streamed frames).
     */
    public function exchange(string $verb, string $path, array $headers, string $body, callable $write): array
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        if (array_key_exists('origin', $headers) && !in_array($headers['origin'], $this->origins, true)) {
            return [403, ''];
        }
        if ($path !== $this->path) {
            return [404, ''];
        }
        if ($verb !== 'POST') {
            return [405, ''];
        }
        if (strlen($body) > 16777216) {
            return [413, ''];
        }
        if (self::media($headers['content-type'] ?? null) !== 'application/json') {
            return [415, ''];
        }
        $accept = is_string($headers['accept'] ?? null) ? $headers['accept'] : '';
        $types = [];
        foreach (explode(',', $accept) as $type) {
            if (!preg_match('/;\s*q\s*=\s*0(?:\.0*)?\s*(?:;|$)/i', $type)) {
                $types[] = self::media($type);
            }
        }
        if (array_diff(['application/json', 'text/event-stream'], $types)) {
            return [406, ''];
        }
        try {
            $frame = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::error(null, -32700, 'Parse error');
        }
        if (!$frame instanceof stdClass || ($frame->jsonrpc ?? null) !== '2.0'
            || !is_string($frame->method ?? null) || property_exists($frame, 'error') || property_exists($frame, 'result')
            || (property_exists($frame, 'id') && !(is_int($frame->id) || is_string($frame->id)))) {
            return self::error(null, -32600, 'Invalid Request');
        }
        $id = $frame->id ?? null;
        $streamed = false;
        $checkToolSchema = null;
        $legacy = false;
        $emit = static function (string $json) use ($write, &$streamed): void {
            $streamed = true;
            // Each physical line needs its own SSE data prefix, including pretty JSON.
            $write("event: message\ndata: " . preg_replace('/\r\n|\r|\n/', "\ndata: ", $json) . "\n\n");
        };
        try {
            if ($id !== null) {
                $params = $frame->params ?? null;
                $meta = $params->_meta ?? null;
                $version = $meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
                // No modern envelope: a 2025-11-25 client. It sends initialize, then only MCP-Protocol-Version on
                // later requests, never routing headers. A Gateway cannot serve it: upstreams live per exchange.
                $legacy = $version === null && $this->app instanceof Server;
            }
            if ($legacy) {
                $requested = $headers['mcp-protocol-version'] ?? null;
                if ($frame->method !== 'initialize' && $requested !== Server::LEGACY_VERSION) {
                    throw new RpcError(-32022, 'Unsupported protocol version', [
                        'supported' => [NativeProtocol::version(), Server::LEGACY_VERSION], 'requested' => $requested,
                    ]);
                }
            } elseif ($id !== null) {
                if (!is_string($version) || $version !== ($headers['mcp-protocol-version'] ?? null)
                    || $frame->method !== ($headers['mcp-method'] ?? null)) {
                    throw new RpcError(-32020, 'Missing or mismatched MCP routing headers');
                }
                if ($version !== NativeProtocol::version()) {
                    throw new RpcError(-32022, 'Unsupported protocol version', [
                        'supported' => [NativeProtocol::version()], 'requested' => $version,
                    ]);
                }
                if (!(($meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null) instanceof stdClass)) {
                    throw new RpcError(-32602, 'Missing client capabilities');
                }
                if ($frame->method === 'initialize') {
                    return self::error($id, -32601, 'Method not found', 404);
                }
                $key = match ($frame->method) {
                    'tools/call', 'prompts/get' => 'name',
                    'resources/read' => 'uri',
                    default => null,
                };
                if ($key !== null) {
                    $name = $params->{$key} ?? null;
                    if (!is_string($name) || self::decoded($headers['mcp-name'] ?? null) !== $name) {
                        throw new RpcError(-32020, 'Missing or mismatched Mcp-Name');
                    }
                    if ($frame->method === 'tools/call') {
                        $checkToolSchema = static fn (?object $schema) => self::checkProperties($schema, $params->arguments ?? null, $headers);
                        if ($this->app instanceof Server) {
                            $checkToolSchema($this->app->toolInputSchema($name));
                        }
                    }
                }
            }
            $notify = $id === null ? null : $emit;
            $reply = $this->app instanceof Gateway
                ? $this->app->handle($body, $notify, $checkToolSchema)
                : $this->app->handle($body, $notify, $legacy);
            if ($id === null && $reply === null) {
                return [202, ''];
            }
            if (!is_string($reply)) {
                throw new RuntimeException('Missing response');
            }
            $result = json_decode($reply, flags: JSON_THROW_ON_ERROR);
            // The downstream endpoint cannot negotiate the upstream's legacy stdio lifecycle.
            if ($frame->method === 'server/discover' && isset($result->result->supportedVersions)) {
                $result->result->supportedVersions = array_values(array_intersect(
                    [NativeProtocol::version()], $result->result->supportedVersions,
                ));
                $reply = json_encode($result, JSON_THROW_ON_ERROR);
            }
            // Error-to-status mapping is a 2026-07-28 rule; a 2025-11-25 client reads JSON-RPC errors only from a 200.
            $status = $legacy ? 200 : match ($result->error->code ?? null) {
                -32601 => 404,
                -32700, -32600, -32602, -32020, -32022 => 400,
                default => 200,
            };
        } catch (Throwable $e) {
            [$status, $reply] = $e instanceof RpcError
                ? self::error($id, $e->getCode(), $e->getMessage(), 400, $e->data)
                : self::error($id, -32603, 'Internal error', 500);
        }
        if ($streamed) {
            $emit($reply);
            return [200, ''];
        }
        return [$status, $reply];
    }

    private static function checkProperties(?object $schema, mixed $args, array $headers): void
    {
        foreach (($schema->properties ?? []) as $key => $property) {
            $value = $args->{$key} ?? null;
            if (isset($property->{'x-mcp-header'})) {
                $field = 'mcp-param-' . strtolower($property->{'x-mcp-header'});
                $expected = match (true) {
                    $value === null => null,
                    is_bool($value) => $value ? 'true' : 'false',
                    is_string($value), is_int($value) => (string) $value,
                    default => throw new RpcError(-32602, 'Invalid mirrored parameter type'),
                };
                if ($expected !== self::decoded($headers[$field] ?? null)) {
                    throw new RpcError(-32020, 'Missing or mismatched ' . $field);
                }
            }
            self::checkProperties(is_object($property) ? $property : null, $value, $headers);
        }
    }

    private static function decoded(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/[^\x20-\x7e\t]/', $value) || trim($value) !== $value) {
            throw new RpcError(-32020, 'Invalid MCP header value');
        }
        if (str_starts_with($value, '=?base64?') && str_ends_with($value, '?=')) {
            $encoded = substr($value, 9, -2);
            $raw = base64_decode($encoded, true);
            if ($raw === false || base64_encode($raw) !== $encoded) {
                throw new RpcError(-32020, 'Invalid MCP header encoding');
            }
            return $raw;
        }
        return $value;
    }

    private static function media(mixed $value): string
    {
        return is_string($value) ? strtolower(trim(explode(';', $value, 2)[0])) : '';
    }

    private static function error(mixed $id, int $code, string $message, int $status = 400, mixed $data = null): array
    {
        $error = compact('code', 'message');
        if ($data !== null) {
            $error['data'] = $data;
        }
        return [$status, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], JSON_THROW_ON_ERROR)];
    }
}
