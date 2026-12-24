<?php

declare(strict_types=1);

namespace Mcp\Tests;

use Error;
use InvalidArgumentException;
use Mcp\NativeProtocol;
use Mcp\RpcError;
use Mcp\Server;
use RuntimeException;
use stdClass;
use Throwable;

require __DIR__ . '/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array<string, mixed> */
function decode(?string $json): array
{
    if ($json === null) {
        throw new RuntimeException('Expected a response frame');
    }
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function frame(string $method, int|string $id, ?array $params = null, ?string $version = null): string
{
    $params ??= [];
    $params['_meta'] = [
        'io.modelcontextprotocol/protocolVersion' => $version ?? NativeProtocol::version(),
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
    ] + (array) ($params['_meta'] ?? []);
    return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);
}

function expectFailure(callable $operation, string $class, string $needle = ''): Throwable
{
    try {
        $operation();
    } catch (Throwable $e) {
        check($e instanceof $class, 'Expected ' . $class . ', got ' . $e::class);
        check($needle === '' || str_contains($e->getMessage(), $needle), 'Unexpected message: ' . $e->getMessage());
        return $e;
    }
    throw new RuntimeException('Expected ' . $class . ' to be thrown');
}

$version = NativeProtocol::version();
check(is_string($version) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $version) === 1, 'NativeProtocol::version() returns a protocol version');

$error = new RpcError(-32022, 'Unsupported protocol version', ['supported' => ['2026-07-28']]);
check($error instanceof RuntimeException, 'RpcError extends RuntimeException');
check($error->getCode() === -32022, 'RpcError code');
check($error->getMessage() === 'Unsupported protocol version', 'RpcError message');
check($error->data === ['supported' => ['2026-07-28']], 'RpcError data');
expectFailure(static function () use ($error): void {
    $error->data = null;
}, Error::class, 'readonly');

$server = new Server('TestServer', '1.2.3');
$server->tool(
    (object) [
        'name' => 'echo',
        'description' => 'Echo text',
        'inputSchema' => (object) ['type' => 'object', 'properties' => (object) ['text' => (object) ['type' => 'string']]],
        'x-vendor' => 'kept',
    ],
    static function (object $params, ?callable $emit): object {
        $text = $params->arguments->text ?? '';
        if ($emit !== null) {
            $emit('notifications/progress', (object) ['progressToken' => $text, 'progress' => 1]);
        }
        return (object) [
            'content' => [(object) ['type' => 'text', 'text' => $text]],
            'structuredContent' => (object) ['echo' => $text],
            'vendor' => (object) ['keep' => true],
        ];
    },
);

$response = decode($server->handle(frame('server/discover', '01')));
check($response['id'] === '01', 'discover preserves the request id');
check($response['result']['resultType'] === 'complete', 'discover resultType');
check($response['result']['supportedVersions'] === [$version, '2025-11-25'], 'discover supported versions');
check($response['result']['capabilities']['tools'] === [], 'discover advertises tools');
check($response['result']['_meta']['io.modelcontextprotocol/serverInfo'] === ['name' => 'TestServer', 'version' => '1.2.3'], 'discover serverInfo');
check($response['result']['ttlMs'] === 0 && $response['result']['cacheScope'] === 'private', 'discover cache hints');

$response = decode($server->handle('{"jsonrpc":"2.0","id":"01","method":"server/discover","params":{}}'));
check($response['error']['code'] === -32602, 'stateless discover always requires modern metadata');
check($response['error']['data'] === ['missing' => ['io.modelcontextprotocol/protocolVersion', 'io.modelcontextprotocol/clientCapabilities']], 'discover missing metadata data');
check($response['id'] === '01', 'discover missing metadata preserves the request id');

$response = decode($server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'));
check($response['error']['code'] === -32602, 'legacy request before initialize requires modern metadata');

// A host may reuse a descriptor template between requests. Registration must
// snapshot it: later policy/schema edits must not change the live catalogue.
$snapshot = new Server('snapshot', '1');
$template = (object) [
    'name' => 'read',
    'inputSchema' => (object) ['type' => 'object', 'properties' => (object) ['id' => (object) ['type' => 'integer']]],
];
$snapshot->tool($template, static fn (): string => 'ok');
$template->inputSchema->properties->id->type = 'string';
check($snapshot->toolInputSchema('read')->properties->id->type === 'integer', 'registration snapshots nested input schema');
$page = decode($snapshot->handle(frame('tools/list', 9)));
check($page['result']['tools'][0]['inputSchema']['properties']['id']['type'] === 'integer', 'list uses the registered snapshot');

$customServer = new Server('Custom', '1', (object) [
    'resources' => (object) ['subscribe' => true],
    'vendor' => 'x',
]);
$response = decode($customServer->handle(frame('server/discover', 7)));
check($response['result']['capabilities']['resources']['subscribe'] === true, 'custom capability preserved');
check($response['result']['capabilities']['vendor'] === 'x', 'vendor capability preserved');
check(!array_key_exists('tools', $response['result']['capabilities']), 'no tools capability without tools');

$response = decode($server->handle(
    '{"jsonrpc":"2.0","id":"01","method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"c","version":"1"}}}'
));
check($response['id'] === '01', 'initialize preserves the request id');
check($response['result']['protocolVersion'] === '2025-11-25', 'initialize answers with the legacy version it supports, not the requested one');
check($response['result']['serverInfo'] === ['name' => 'TestServer', 'version' => '1.2.3'], 'initialize serverInfo');
check(!array_key_exists('resultType', $response['result']), 'legacy result has no resultType');
check($response['result']['capabilities']['tools'] === [], 'initialize advertises tools');

$response = decode($server->handle('{"jsonrpc":"2.0","id":"01","method":"server/discover","params":{}}'));
check($response['error']['code'] === -32602, 'stateless discover stays modern after a legacy initialize');

$hello = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"c","version":"1"}}}';
foreach (['' => false, '0' => true, "Start with list.\nThen \"read\" – ok." => true] as $text => $sent) {
    $text = (string) $text;
    $guided = new Server('Guided', '1', instructions: $text);
    foreach ([frame('server/discover', 1), $hello] as $request) {
        $result = decode($guided->handle($request))['result'];
        check(array_key_exists('instructions', $result) === $sent, 'instructions are sent only when there are any');
        check(($result['instructions'] ?? '') === $text, 'instructions reach the client unchanged');
    }
}

$gated = new Server('Gated', '1');
$response = decode($gated->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'));
check(($response['error']['code'] ?? null) === -32602, 'initialize requires protocolVersion, capabilities and clientInfo');

$response = decode($gated->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"_meta":[]}}'));
check($response['error']['code'] === -32602, 'native validation rejects an initialize with a non-object _meta');
$response = decode($gated->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'));
check($response['error']['code'] === -32602, 'rejected initialize does not unlock legacy requests');
$response = decode($gated->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"c","version":"1"}}}'));
check($response['result']['protocolVersion'] === '2025-11-25', 'initialize requesting the supported legacy version is answered verbatim');
$response = decode($gated->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'));
check($response['result']['tools'] === [] && !array_key_exists('resultType', $response['result']), 'legacy requests allowed after initialize');

$response = decode($server->handle(
    '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/clientCapabilities":{}}}}'
));
check($response['error']['code'] === -32602, 'missing protocolVersion is invalid params');
check($response['error']['data'] === ['missing' => ['io.modelcontextprotocol/protocolVersion']], 'missing protocolVersion data');

$response = decode($server->handle(
    '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":' . json_encode($version, JSON_THROW_ON_ERROR) . '}}}'
));
check($response['error']['code'] === -32602, 'missing clientCapabilities is invalid params');
check($response['error']['data'] === ['missing' => ['io.modelcontextprotocol/clientCapabilities']], 'missing clientCapabilities data');

$response = decode($server->handle(
    '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":7,"io.modelcontextprotocol/clientCapabilities":{}}}}'
));
check($response['error']['code'] === -32602, 'protocolVersion must be a string');

$response = decode($server->handle(
    '{"jsonrpc":"2.0","id":"01","method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"1900-01-01","io.modelcontextprotocol/clientCapabilities":{}}}}'
));
check($response['error']['code'] === -32022, 'unsupported version error code');
check($response['error']['data'] === ['supported' => [$version, '2025-11-25'], 'requested' => '1900-01-01'], 'unsupported version data');
check($response['id'] === '01', 'unsupported version preserves the request id');

$response = decode($server->handle(frame('tools/list', 0)));
check($response['id'] === 0, 'tools/list preserves the request id');
check($response['result']['resultType'] === 'complete', 'tools/list resultType');
check($response['result']['tools'][0]['name'] === 'echo', 'tools/list tool name');
check($response['result']['tools'][0]['x-vendor'] === 'kept', 'tools/list preserves unknown fields');
check($response['result']['ttlMs'] === 0 && $response['result']['cacheScope'] === 'private', 'tools/list cache hints');

$response = decode($server->handle('{"jsonrpc":"2.0","id":"01","method":"tools/list","params":{}}'));
check(!array_key_exists('resultType', $response['result']), 'legacy tools/list after initialize has no resultType');
check($response['result']['tools'][0]['name'] === 'echo', 'legacy tools/list tool name');

$seen = null;
$emitted = [];
$server->tool(
    (object) ['name' => 'raw', 'inputSchema' => (object) ['type' => 'object']],
    static function (object $params, ?callable $emit) use (&$seen): object {
        $seen = $params;
        $emit('notifications/progress', (object) ['progressToken' => 9, 'progress' => 1]);
        return (object) ['content' => [], 'vendor' => (object) ['keep' => true]];
    },
);
$response = decode($server->handle(
    frame('tools/call', '01', [
        'name' => 'raw',
        'arguments' => ['a' => 1],
        'inputResponses' => ['q' => ['action' => 'accept', 'content' => ['name' => 'Ada']]],
        'requestState' => 'opaque',
        '_meta' => ['io.modelcontextprotocol/progressToken' => 9],
        'unknown' => ['x' => 1],
    ]),
    static function (string $json) use (&$emitted): void {
        $emitted[] = $json;
    },
));
check($seen instanceof stdClass, 'handler receives an object');
check($seen->name === 'raw', 'handler receives raw params');
check((array) $seen->arguments === ['a' => 1], 'handler receives arguments');
check($seen->inputResponses->q->content->name === 'Ada', 'handler receives inputResponses');
check($seen->requestState === 'opaque', 'handler receives requestState');
check($seen->_meta->{'io.modelcontextprotocol/progressToken'} === 9, 'handler receives _meta');
check($seen->unknown->x === 1, 'handler receives unknown fields');
check($response['result']['resultType'] === 'complete', 'tool result resultType');
check($response['result']['vendor'] === ['keep' => true], 'tool result preserves unknown fields');
check(count($emitted) === 1, 'one notification emitted');
check(decode($emitted[0]) === [
    'jsonrpc' => '2.0',
    'method' => 'notifications/progress',
    'params' => ['progressToken' => 9, 'progress' => 1],
], 'emitted notification frame');

$response = decode($server->handle(frame('tools/call', 1, ['name' => 'missing'])));
check($response['error']['code'] === -32602, 'unknown tool is a protocol error');
check($response['error']['message'] === 'Unknown tool: missing', 'unknown tool message');

$server->tool(
    (object) ['name' => 'boom', 'inputSchema' => (object) ['type' => 'object']],
    static function (): never {
        throw new RuntimeException('boom');
    },
);
$response = decode($server->handle(frame('tools/call', 2, ['name' => 'boom'])));
check(!array_key_exists('error', $response), 'tool exception is not a protocol error');
check($response['result']['isError'] === true, 'tool exception isError');
check($response['result']['content'] === [['type' => 'text', 'text' => 'Tool execution failed']], 'tool exception content is generic');
check($response['result']['resultType'] === 'complete', 'tool exception resultType');

$server->tool(
    (object) ['name' => 'cap', 'inputSchema' => (object) ['type' => 'object']],
    static function (): never {
        throw new RpcError(-32021, 'Missing required client capability', ['requiredCapabilities' => ['roots']]);
    },
);
$response = decode($server->handle(frame('tools/call', 3, ['name' => 'cap'])));
check($response['error']['code'] === -32021, 'tool RpcError code');
check($response['error']['data'] === ['requiredCapabilities' => ['roots']], 'tool RpcError data');

$server->tool((object) ['name' => 'text', 'inputSchema' => (object) ['type' => 'object']], static fn (): string => 'hello');
$response = decode($server->handle(frame('tools/call', 4, ['name' => 'text'])));
check($response['result']['content'] === [['type' => 'text', 'text' => 'hello']], 'string result wrapped as content');
check($response['result']['resultType'] === 'complete', 'string result resultType');

$server->tool((object) ['name' => 'void', 'inputSchema' => (object) ['type' => 'object']], static fn (): ?array => null);
$response = decode($server->handle(frame('tools/call', 5, ['name' => 'void'])));
check($response['result']['content'] === [], 'null result empty content');

$server->tool((object) ['name' => 'structured', 'inputSchema' => (object) ['type' => 'object']], static fn (): array => ['structuredContent' => ['a' => 1]]);
$response = decode($server->handle(frame('tools/call', 7, ['name' => 'structured'])));
check($response['result']['content'] === [], 'structured result gets empty content');
check($response['result']['structuredContent'] === ['a' => 1], 'structured content preserved');

$server->tool(
    (object) ['name' => 'mrtr', 'inputSchema' => (object) ['type' => 'object']],
    static fn (): array => [
        'resultType' => 'input_required',
        'inputRequests' => ['q' => ['method' => 'elicitation/create', 'params' => ['message' => 'Name?']]],
        'requestState' => 'opaque-state',
    ],
);
$response = decode($server->handle(frame('tools/call', 6, ['name' => 'mrtr'])));
check($response['result']['resultType'] === 'input_required', 'MRTR resultType preserved');
check($response['result']['requestState'] === 'opaque-state', 'MRTR requestState preserved');
check(!array_key_exists('content', $response['result']), 'MRTR result has no content');

$response = decode($server->handle('{"jsonrpc":"2.0","id":"01","method":"tools/call","params":{"name":"text"}}'));
check(!array_key_exists('resultType', $response['result']), 'legacy tool result has no resultType');
check($response['result']['content'] === [['type' => 'text', 'text' => 'hello']], 'legacy tool result');

$server->on('custom/sum', static function (object $params, ?callable $emit): object {
    return (object) [
        'resultType' => 'complete',
        'sum' => ($params->a ?? 0) + ($params->b ?? 0),
        'meta' => $params->_meta ?? null,
        'unknown' => $params->x ?? null,
    ];
});
$response = decode($server->handle(frame('custom/sum', '01', ['a' => 2, 'b' => 3, 'x' => ['keep' => 1]])));
check($response['id'] === '01', 'custom method preserves the request id');
check($response['result']['sum'] === 5, 'custom method result');
check($response['result']['meta']['io.modelcontextprotocol/protocolVersion'] === $version, 'custom method receives _meta');
check($response['result']['unknown'] === ['keep' => 1], 'custom method receives unknown fields');

$response = decode($server->handle('{"jsonrpc":"2.0","id":1,"method":"custom/sum","params":{"a":2,"b":3}}'));
check($response['result']['sum'] === 5, 'legacy custom method result');
check($response['result']['meta'] === null, 'legacy custom method has no _meta');

$server->on('custom/fail', static function (): never {
    throw new RuntimeException('broken');
});
$response = decode($server->handle(frame('custom/fail', 1)));
check($response['error']['code'] === -32603, 'custom exception code');
check($response['error']['message'] === 'Internal error', 'custom exception message is generic');
check(!str_contains(json_encode($response, JSON_THROW_ON_ERROR), 'broken'), 'custom exception details are not disclosed');

$server->on('custom/rpc', static function (): never {
    throw new RpcError(-32020, 'Header mismatch', ['header' => 'x']);
});
$response = decode($server->handle(frame('custom/rpc', 2)));
check($response['error']['code'] === -32020, 'custom RpcError code');
check($response['error']['data'] === ['header' => 'x'], 'custom RpcError data');

$response = decode($server->handle(frame('nope/method', 1)));
check($response['error']['code'] === -32601, 'unknown method code');
check($response['id'] === 1, 'unknown method preserves the request id');

$hits = 0;
$server->on('notifications/progress', static function () use (&$hits): void {
    $hits++;
});
check($server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}') === null, 'initialized notification is silent');
check($server->handle('{"jsonrpc":"2.0","method":"notifications/progress","params":{"progressToken":1,"progress":1}}') === null, 'progress notification is silent');
check($hits === 1, 'notification handler invoked');
check($server->handle('{"jsonrpc":"2.0","method":"notifications/progress","params":[]}') === null, 'malformed notification is silent');
check($hits === 1, 'malformed notification not dispatched');

$server->on('notifications/boom', static function (): never {
    throw new RuntimeException('notification failure');
});
check($server->handle('{"jsonrpc":"2.0","method":"notifications/boom"}') === null, 'notification failure is silent');

$emittedForNotification = false;
$server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}', static function () use (&$emittedForNotification): void {
    $emittedForNotification = true;
});
check(!$emittedForNotification, 'notifications are not emitted');

$response = decode($server->handle('not json'));
check($response === ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 'parse error frame');

$response = decode($server->handle('[]'));
check($response['error']['code'] === -32600 && $response['id'] === null, 'array frame is invalid');

$response = decode($server->handle('{"jsonrpc":"1.0","method":"tools/list","id":1}'));
check($response['error']['code'] === -32600 && $response['id'] === null, 'wrong jsonrpc version');

$response = decode($server->handle('{"jsonrpc":"2.0","method":"tools/list","id":null}'));
check($response['error']['code'] === -32600 && $response['id'] === null, 'null id');

$response = decode($server->handle('{"jsonrpc":"2.0","method":"tools/list","id":[1]}'));
check($response['error']['code'] === -32600 && $response['id'] === null, 'array id');

$response = decode($server->handle('{"jsonrpc":"2.0","method":"tools/list","id":1.5}'));
check($response['error']['code'] === -32600 && $response['id'] === null, 'float id');

$response = decode($server->handle('{"jsonrpc":"2.0","method":"tools/list","id":1,"params":[]}'));
check($response['error']['code'] === -32602 && $response['id'] === 1, 'array params');

$response = decode($server->handle('{"jsonrpc":"2.0","id":1,"result":{}}'));
check($response['error']['code'] === -32600 && $response['id'] === 1, 'response frame rejected');

check($server->handle('{"jsonrpc":"2.0","result":{}}') === null, 'response notification is silent');

NativeProtocol::validateClientMessage(frame('tools/list', 1));
expectFailure(static fn () => NativeProtocol::validateClientMessage('{"jsonrpc":"2.0","id":1,"method":"custom/x","params":{"_meta":[]}}'), Throwable::class);
$response = decode($server->handle(frame('tools/call', 1, ['name' => 'text', 'arguments' => 'bad'])));
check($response['error']['code'] === -32602 && $response['error']['message'] === 'Invalid params: arguments must be an object', 'non-object arguments is invalid params');

$fresh = new Server('Fresh', '1');
expectFailure(static function () use ($fresh): void {
    $fresh->tool((object) ['name' => 'x'], static fn (): ?array => null);
}, InvalidArgumentException::class, 'inputSchema');
expectFailure(static function () use ($fresh): void {
    $fresh->tool((object) ['inputSchema' => (object) ['type' => 'object']], static fn (): ?array => null);
}, InvalidArgumentException::class, 'name');
$fresh->tool((object) ['name' => 'dup', 'inputSchema' => (object) ['type' => 'object']], static fn (): ?array => null);
expectFailure(static function () use ($fresh): void {
    $fresh->tool((object) ['name' => 'dup', 'inputSchema' => (object) ['type' => 'object']], static fn (): ?array => null);
}, InvalidArgumentException::class, 'already');
expectFailure(static function () use ($fresh): void {
    $fresh->on('tools/list', static fn (): ?array => null);
}, InvalidArgumentException::class, 'built-in');
$fresh->on('custom/x', static fn (): ?array => null);
expectFailure(static function () use ($fresh): void {
    $fresh->on('custom/x', static fn (): ?array => null);
}, InvalidArgumentException::class, 'already');

$schema = $fresh->toolInputSchema('dup');
check($schema instanceof stdClass && $schema->type === 'object', 'toolInputSchema returns the registered schema');
check($fresh->toolInputSchema('missing') === null, 'toolInputSchema null for unknown tool');
$schema->type = 'mutated';
$schema->added = true;
$list = decode($fresh->handle(frame('tools/list', 1)));
check($list['result']['tools'][0]['inputSchema'] === ['type' => 'object'], 'toolInputSchema returns a copy');
expectFailure(static function () use ($fresh): void {
    $fresh->tool((object) ['name' => 'arr', 'inputSchema' => ['type' => 'object']], static fn (): ?array => null);
}, InvalidArgumentException::class, 'object inputSchema');

echo "Server tests passed\n";
