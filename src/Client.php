<?php

declare(strict_types=1);

namespace Mcp;

use Closure;
use LogicException;
use stdClass;
use Throwable;
use UnexpectedValueException;

final class Client
{
    private const string LEGACY = '2025-11-25';
    private int $sequence = 0;
    private bool $busy = false;
    /** Names whose routing schemas the RMCP HTTP transport has learned on this connection. */
    private array $httpTools = [];
    private ?Closure $peerRequest = null;
    public private(set) string $version;
    public private(set) stdClass $serverInfo;

    private function __construct(
        private readonly Connection $connection,
        private readonly object $identity,
        private readonly object $capabilities,
        private readonly float $timeout,
        bool $legacy,
        private readonly bool $http,
    ) {
        $this->version = $legacy ? self::LEGACY : NativeProtocol::version();
        if ($legacy) {
            $result = $this->request('initialize', (object) [
                'protocolVersion' => $this->version,
                'clientInfo' => $identity,
                'capabilities' => $capabilities,
            ]);
            if (($result->protocolVersion ?? null) !== $this->version) {
                throw new UnexpectedValueException('Unsupported legacy protocol version');
            }
            $this->serverInfo = $result;
            $this->notify('notifications/initialized');
        } else {
            $result = $this->request('server/discover');
            if (!in_array($this->version, $result->supportedVersions ?? [], true)) {
                throw new UnexpectedValueException('Upstream does not advertise ' . $this->version);
            }
            $this->serverInfo = $result;
        }
    }

    public static function stdio(
        array $argv,
        ?object $identity = null,
        ?object $capabilities = null,
        float $timeout = 30,
        bool $legacy = false,
    ): self {
        return self::connect(static fn () => NativeTransport::stdio($argv), $identity, $capabilities, $timeout, $legacy, false);
    }

    public static function http(
        string $url,
        #[\SensitiveParameter] ?string $token = null,
        ?object $identity = null,
        ?object $capabilities = null,
        float $timeout = 30,
        bool $legacy = false,
    ): self {
        return self::connect(static fn () => NativeTransport::http($url, $token), $identity, $capabilities, $timeout, $legacy, true);
    }

    private static function connect(Closure $open, ?object $id, ?object $caps, float $timeout, bool $legacy, bool $http): self
    {
        Connection::deadline($timeout);
        $id ??= (object) ['name' => 'muvon-mcp', 'version' => phpversion('mcp')];
        $caps ??= new stdClass();
        $connection = new Connection($open());
        try {
            return new self($connection, $id, $caps, $timeout, $legacy, $http);
        } catch (RpcError $e) {
            $connection->close();
            // Only a failed discovery probe is replayable. Never reissue a tool call.
            if (!$legacy && ($e->getCode() === -32601 || ($e->getCode() === -32022
                && in_array(self::LEGACY, $e->data->supported ?? [], true)))) {
                return new self(new Connection($open()), $id, $caps, $timeout, true, $http);
            }
            throw $e;
        } catch (Throwable $e) {
            $connection->close();
            throw $e;
        }
    }

    /** Handle incoming legacy sampling/roots/elicitation or a custom peer request. */
    public function onPeerRequest(callable $handler): void
    {
        $this->peerRequest = Closure::fromCallable($handler);
    }

    public function notify(string $method, ?object $params = null): void
    {
        if ($this->busy) {
            throw new LogicException('Cannot write from a second reader during an exchange');
        }
        $message = ['jsonrpc' => '2.0', 'method' => $method];
        if ($params !== null) {
            $message['params'] = $params;
        }
        $this->connection->send(json_encode($message, JSON_THROW_ON_ERROR), Connection::deadline($this->timeout));
    }

    /**
     * Send any core or extension method. The callback receives the entire
     * notification. Handle input_required by explicitly retrying with the
     * supplied requestState and inputResponses; never implicitly approve input.
     */
    public function request(string $method, ?object $params = null, ?callable $onNotification = null): stdClass
    {
        if ($this->busy) {
            throw new LogicException('One in-flight request per client; use a second client for concurrency');
        }
        if ($this->http && $this->version !== self::LEGACY && $method === 'tools/call'
            && is_string($params->name ?? null) && !isset($this->httpTools[$params->name])) {
            // A direct call (without an earlier tools/list) must still mirror
            // schema-declared headers. Never send or replay the call while discovering.
            $cursor = null;
            $seen = [];
            do {
                $page = $this->listTools($cursor);
                if (isset($this->httpTools[$params->name])) {
                    break;
                }
                $cursor = $page->nextCursor ?? null;
                if ($cursor === null) {
                    throw new RpcError(-32602, 'Unknown or invalid HTTP tool definition');
                }
                if (!is_string($cursor) || isset($seen[$cursor]) || count($seen) >= 100) {
                    throw new UnexpectedValueException('Invalid or excessive catalogue pagination');
                }
                $seen[$cursor] = true;
            } while (true);
        }
        $params = (object) (array) $params;
        if ($this->version !== self::LEGACY) {
            $params->_meta = (object) [
                ...(array) ($params->_meta ?? null),
                'io.modelcontextprotocol/protocolVersion' => $this->version,
                'io.modelcontextprotocol/clientCapabilities' => $this->capabilities,
                'io.modelcontextprotocol/clientInfo' => $this->identity,
            ];
        }
        $id = ++$this->sequence;
        $wire = json_encode(['jsonrpc' => '2.0', 'method' => $method, 'id' => $id, 'params' => $params], JSON_THROW_ON_ERROR);
        NativeProtocol::validateClientMessage($wire);
        $deadline = Connection::deadline($this->timeout);
        $this->busy = true;
        try {
            $this->connection->send($wire, $deadline);
            while (true) {
                $raw = $this->connection->receive($deadline);
                NativeProtocol::validateServerMessage($raw);
                $msg = json_decode($raw, flags: JSON_THROW_ON_ERROR);
                if (isset($msg->method)) {
                    if (property_exists($msg, 'id')) {
                        $this->answer($msg, $deadline);
                    } elseif ($onNotification !== null) {
                        $onNotification($msg);
                    }
                    continue;
                }
                if (($msg->id ?? null) !== $id) {
                    throw new UnexpectedValueException('Mismatched JSON-RPC response id');
                }
                if (isset($msg->error)) {
                    break;
                }
                if (!($msg->result instanceof stdClass) || ($this->version !== self::LEGACY
                    && !is_string($msg->result->resultType ?? null))) {
                    throw new UnexpectedValueException('Invalid result envelope for negotiated MCP version');
                }
                if ($this->http && $method === 'tools/list') {
                    foreach ($msg->result->tools ?? [] as $tool) {
                        $this->httpTools[$tool->name] = true;
                    }
                }
                return $msg->result;
            }
        } catch (Throwable $e) {
            // A late response cannot safely be reused after an interrupted exchange.
            $this->close();
            throw $e;
        } finally {
            $this->busy = false;
        }
        throw new RpcError($msg->error->code, $msg->error->message, $msg->error->data ?? null);
    }

    private function answer(stdClass $msg, float $deadline): void
    {
        $reply = ['jsonrpc' => '2.0', 'id' => $msg->id];
        try {
            if ($this->version !== self::LEGACY || $this->peerRequest === null) {
                throw new RpcError(-32601, 'Unsupported peer method');
            }
            $reply['result'] = ($this->peerRequest)($msg->method, $msg->params ?? new stdClass());
        } catch (RpcError $e) {
            $reply['error'] = ['code' => $e->getCode(), 'message' => $e->getMessage(), 'data' => $e->data];
        } catch (Throwable) {
            $reply['error'] = ['code' => -32603, 'message' => 'Internal error'];
        }
        $this->connection->send(json_encode($reply, JSON_THROW_ON_ERROR), $deadline);
    }

    public function listTools(?string $cursor = null): stdClass
    {
        return $this->request('tools/list', $cursor === null ? null : (object) ['cursor' => $cursor]);
    }

    public function listPrompts(?string $cursor = null): stdClass
    {
        return $this->request('prompts/list', $cursor === null ? null : (object) ['cursor' => $cursor]);
    }

    public function getPrompt(string $name, ?object $arguments = null): stdClass
    {
        return $this->request('prompts/get', (object) ['name' => $name, 'arguments' => $arguments ?? new stdClass()]);
    }

    public function listResources(?string $cursor = null): stdClass
    {
        return $this->request('resources/list', $cursor === null ? null : (object) ['cursor' => $cursor]);
    }

    public function listResourceTemplates(?string $cursor = null): stdClass
    {
        return $this->request('resources/templates/list', $cursor === null ? null : (object) ['cursor' => $cursor]);
    }

    public function readResource(string $uri): stdClass
    {
        return $this->request('resources/read', (object) ['uri' => $uri]);
    }

    public function complete(object $ref, object $argument, ?object $context = null): stdClass
    {
        $params = (object) ['ref' => $ref, 'argument' => $argument];
        if ($context !== null) {
            $params->context = $context;
        }
        return $this->request('completion/complete', $params);
    }

    public function listen(object $notifications, callable $onNotification): stdClass
    {
        $id = $this->sequence + 1;
        $key = 'io.modelcontextprotocol/subscriptionId';
        $ack = false;
        $result = $this->request('subscriptions/listen', (object) ['notifications' => $notifications],
            static function (object $event) use ($onNotification, $id, $key, &$ack): void {
                if (($event->params->_meta->{$key} ?? null) !== $id) {
                    return; // Other subscriptions may interleave on stdio.
                }
                if (!$ack && $event->method !== 'notifications/subscriptions/acknowledged') {
                    throw new UnexpectedValueException('Subscription event before acknowledgement');
                }
                $ack = true;
                $onNotification($event);
            });
        if (!$ack || ($result->_meta->{$key} ?? null) !== $id) {
            throw new UnexpectedValueException('Invalid subscription completion');
        }
        return $result;
    }

    /** Explicit consent boundary: the application answers each requested input.
     * A transport error is never retried, and a state token is never reused on another request.
     */
    public function requestWithInput(string $method, object $params, callable $answer, int $maxRounds = 4): stdClass
    {
        if ($maxRounds < 0) {
            throw new \InvalidArgumentException('Negative MRTR round limit');
        }
        $attempt = clone $params;
        for ($round = 0; ; ++$round) {
            $result = $this->request($method, $attempt);
            if (($result->resultType ?? null) !== 'input_required') {
                return $result;
            }
            if (!in_array($method, ['tools/call', 'prompts/get', 'resources/read'], true)) {
                throw new UnexpectedValueException('Input requested on a method that does not support MRTR');
            }
            if ($round >= $maxRounds) {
                throw new UnexpectedValueException('MRTR round limit exceeded');
            }
            $attempt = clone $params;
            unset($attempt->requestState, $attempt->inputResponses);
            if (isset($result->requestState)) {
                $attempt->requestState = $result->requestState;
            }
            if (isset($result->inputRequests)) {
                $attempt->inputResponses = new stdClass();
                foreach ($result->inputRequests as $key => $input) {
                    $attempt->inputResponses->{$key} = $answer($input, $key);
                }
            }
        }
    }

    public function callTool(string $name, ?object $arguments = null, ?callable $onNotification = null): ToolResult
    {
        return new ToolResult($this->request('tools/call', (object) [
            'name' => $name, 'arguments' => $arguments ?? new stdClass(),
        ], $onNotification));
    }

    public function close(): void
    {
        $this->connection->close();
    }
}
