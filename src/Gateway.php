<?php

declare(strict_types=1);

namespace Mcp;

use Closure;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

/** One modern downstream exchange per upstream connection. No shared session or request ids. */
final readonly class Gateway
{
    private function __construct(private Closure $open, private bool $http, private float $timeout)
    {
    }

    /** The operator owns argv, the endpoint and credentials; never use parameters from a downstream request. */
    public static function stdio(array $argv, float $timeout = 30): self
    {
        return new self(static fn () => NativeTransport::stdio($argv), false, $timeout);
    }

    public static function http(string $url, #[\SensitiveParameter] ?string $token = null, float $timeout = 30): self
    {
        return new self(static fn () => NativeTransport::http($url, $token), true, $timeout);
    }

    public function handle(string $json, ?callable $emit = null, ?callable $checkToolSchema = null): ?string
    {
        try {
            $req = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::error(null, -32700, 'Parse error');
        }
        if (!$req instanceof stdClass || ($req->jsonrpc ?? null) !== '2.0' || !is_string($req->method ?? null)
            || property_exists($req, 'result') || property_exists($req, 'error')
            || (property_exists($req, 'id') && !(is_int($req->id) || is_string($req->id)))) {
            return self::error(null, -32600, 'Invalid Request');
        }
        $id = $req->id ?? null;
        try {
            NativeProtocol::validateClientMessage($json);
        } catch (Throwable) {
            return $id === null ? null : self::error($id, -32602, 'Invalid params');
        }
        try {
            $meta = $req->params->_meta ?? new stdClass();
            if ($id !== null) {
                if ($req->method === 'initialize') {
                    throw new RpcError(-32601, 'Gateway requires modern per-request metadata');
                }
                $version = $meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
                if (!is_string($version) || !(($meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null) instanceof stdClass)) {
                    throw new RpcError(-32602, 'Missing request metadata');
                }
                if ($version !== NativeProtocol::version()) {
                    throw new RpcError(-32022, 'Unsupported protocol version', ['supported' => [NativeProtocol::version()], 'requested' => $version]);
                }
            }
            $deadline = Connection::deadline($this->timeout);
            $link = new Connection(($this->open)());
            try {
                if ($this->http && $req->method !== 'server/discover') {
                    // RMCP's first HTTP POST is a lifecycle probe. Its bootstrap
                    // path does not retain tools/list schemas or stream progress.
                    $probeMeta = (object) ((array) $meta + [
                        'io.modelcontextprotocol/protocolVersion' => NativeProtocol::version(),
                        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
                    ]);
                    $info = $this->probe($link, $deadline, 'server/discover', (object) ['_meta' => $probeMeta]);
                    if (!in_array(NativeProtocol::version(), $info->supportedVersions ?? [], true)) {
                        throw new RuntimeException('Upstream does not support the modern protocol');
                    }
                }
                if ($id !== null && $req->method === 'tools/call' && ($this->http || $checkToolSchema !== null)) {
                    $schema = $this->toolInputSchema($link, $deadline, $req->params->name, $meta);
                    if ($checkToolSchema !== null) {
                        $checkToolSchema($schema);
                    }
                }
                $reply = $this->exchange($link, $deadline, $json, $id, $emit);
                if ($req->method === 'server/discover' && $reply !== null) {
                    $frame = json_decode($reply, flags: JSON_THROW_ON_ERROR);
                    if (isset($frame->result->supportedVersions)) {
                        $frame->result->supportedVersions = array_values(array_intersect([NativeProtocol::version()], $frame->result->supportedVersions));
                        return json_encode($frame, JSON_THROW_ON_ERROR);
                    }
                }
                return $reply;
            } finally {
                $link->close();
            }
        } catch (RpcError $e) {
            return $id === null ? null : self::error($id, $e->getCode(), $e->getMessage(), $e->data);
        } catch (Throwable) {
            // Never expose the upstream URL, argv, credentials or native diagnostics in a protocol frame.
            return $id === null ? null : self::error($id, -32603, 'Upstream exchange failed');
        }
    }

    private function probe(Connection $link, float $deadline, string $method, object $params): object
    {
        $probe = json_encode(['jsonrpc' => '2.0', 'id' => 'probe', 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);
        $res = json_decode($this->exchange($link, $deadline, $probe, 'probe', null), flags: JSON_THROW_ON_ERROR);
        if (isset($res->error)) {
            throw new RpcError($res->error->code, $res->error->message, $res->error->data ?? null);
        }
        return $res->result;
    }

    private function toolInputSchema(Connection $link, float $deadline, string $name, object $meta): object
    {
        $params = (object) ['_meta' => $meta];
        $seen = [];
        do {
            $page = $this->probe($link, $deadline, 'tools/list', $params);
            if (!is_array($page->tools ?? null)) {
                throw new RuntimeException('Cannot validate upstream tool headers');
            }
            foreach ($page->tools as $tool) {
                if ($tool->name === $name) {
                    return $tool->inputSchema;
                }
            }
            $cursor = $page->nextCursor ?? null;
            if ($cursor === null) {
                break;
            }
            if (!is_string($cursor) || isset($seen[$cursor]) || count($seen) >= 100) {
                throw new RuntimeException('Invalid or excessive catalogue pagination');
            }
            $seen[$cursor] = true;
            $params->cursor = $cursor;
        } while (true);
        throw new RpcError(-32602, 'Unknown tool');
    }

    private function exchange(Connection $link, float $deadline, string $json, int|string|null $id, ?callable $emit): ?string
    {
        // Compact pretty JSON without decoding and rounding large numbers.
        $link->send(str_replace(["\r", "\n"], '', $json), $deadline);
        if ($id === null) {
            return null;
        }
        while (true) {
            $frame = $link->receive($deadline);
            NativeProtocol::validateServerMessage($frame);
            $message = json_decode($frame, flags: JSON_THROW_ON_ERROR);
            if (isset($message->method)) {
                if (property_exists($message, 'id')) {
                    throw new RuntimeException('Modern gateway cannot forward legacy server requests');
                }
                if ($emit !== null) {
                    $emit($frame);
                }
                continue;
            }
            if (($message->id ?? null) !== $id) {
                throw new RuntimeException('Upstream returned a different request id');
            }
            return $frame;
        }
    }

    private static function error(int|string|null $id, int $code, string $message, mixed $data = null): string
    {
        $error = compact('code', 'message');
        if ($data !== null) {
            $error['data'] = $data;
        }
        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], JSON_THROW_ON_ERROR);
    }
}
