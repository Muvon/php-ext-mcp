<?php

declare(strict_types=1);

use Mcp\HttpServer;
use Mcp\NativeProtocol;
use Mcp\Server;

require __DIR__ . '/bootstrap.php';
$calls = 0;
// A fresh Server per request, as a stateless host builds one: nothing from an earlier request can carry over.
$newServer = static function () use (&$calls): Server {
    $server = new Server('http-test', '1');
    $schema = (object) ['type' => 'object', 'properties' => (object) ['nested' => (object) [
        'type' => 'object', 'properties' => (object) ['label' => (object) ['type' => 'string', 'x-mcp-header' => 'Label']],
    ]]];
    $server->tool((object) ['name' => 'echo', 'inputSchema' => $schema], static function ($p, $emit) use (&$calls): object {
        ++$calls;
        $emit('notifications/progress', (object) ['progress' => 1, 'progressToken' => 0]);
        return (object) ['structuredContent' => $p->arguments];
    });
    return $server;
};
$app = new HttpServer($newServer(), ['https://allowed.example']);
$headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
    'Mcp-Protocol-Version' => NativeProtocol::version(), 'Mcp-Method' => 'tools/call',
    'Mcp-Name' => 'echo', 'Mcp-Param-Label' => '=?base64?' . base64_encode(' café') . '?='];
$frame = ['jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => '0', 'params' => [
    'name' => 'echo', 'arguments' => ['nested' => ['label' => ' café']], '_meta' => [
        'io.modelcontextprotocol/protocolVersion' => NativeProtocol::version(),
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
    ],
]];
$events = [];
$post = static function ($frame, $headers, $verb = 'POST', $path = '/mcp') use ($app, &$events): array {
    return $app->exchange($verb, $path, $headers, is_string($frame) ? $frame : json_encode($frame),
        static function ($event) use (&$events) { $events[] = $event; });
};
function check(bool $ok, string $why): void {
    if (!$ok) { throw new RuntimeException($why); }
}
foreach ([
    ['GET', '/mcp', [], 405], ['POST', '/no', [], 404],
    ['POST', '/mcp', ['Origin' => 'https://untrusted.example'], 403],
    ['POST', '/mcp', ['Content-Type' => 'text/plain'], 415],
    ['POST', '/mcp', ['Accept' => 'application/json, text/event-stream;q=0'], 406],
] as [$verb, $path, $override, $status]) {
    check($post($frame, $override + $headers, $verb, $path)[0] === $status, "Expected HTTP $status");
}
foreach (['Mcp-Method', 'Mcp-Protocol-Version', 'Mcp-Name', 'Mcp-Param-Label'] as $field) {
    foreach ([null, 'different', ['duplicate', 'value']] as $bad) {
        $h = $headers;
        if ($bad === null) { unset($h[$field]); } else { $h[$field] = $bad; }
        [$status, $reply] = $post($frame, $h);
        check($status === 400 && json_decode($reply)->error->code === -32020, "$field mismatch");
    }
}
check($calls === 0 && $events === [], 'Rejected HTTP request reached tool');
[$status, $reply] = $post($frame, ['Origin' => 'https://allowed.example'] + $headers);
check($status === 200 && $reply === '' && count($events) === 2 && $calls === 1, 'Streaming response');
check(str_contains($events[0], 'notifications/progress') && str_contains($events[1], '"id":"0"'), 'Ordered SSE frames');
$frame['method'] = $headers['Mcp-Method'] = 'not/registered';
[$status, $reply] = $post($frame, $headers);
check($status === 404 && json_decode($reply)->error->code === -32601, 'Unknown method HTTP status');
$frame['method'] = $headers['Mcp-Method'] = 'server/discover';
[$status, $reply] = $post($frame, $headers);
check($status === 200 && json_decode($reply)->result->supportedVersions === [NativeProtocol::version()], 'JSON response');
$ping = ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping', 'params' => ['_meta' => $frame['params']['_meta']]];
[$status, $reply] = $post($ping, ['Mcp-Method' => 'ping'] + $headers);
check($status === 404 && json_decode($reply)->error->code === -32601, 'Modern ping is not a 2026-07-28 method');
$frame['params']['_meta']['io.modelcontextprotocol/protocolVersion'] = $headers['Mcp-Protocol-Version'] = '2030-01-01';
[$status, $reply] = $post($frame, $headers);
check($status === 400 && json_decode($reply)->error->code === -32022, 'Unsupported version');
check($post('{', $headers)[0] === 400, 'Invalid JSON');
check($post(['jsonrpc' => '2.0','method' => 'notifications/test'], $headers) === [202, ''], 'Notification acknowledgement');

// A 2025-11-25 client: initialize, then plain requests that carry only MCP-Protocol-Version.
$legacyPost = static function (array $frame, array $headers) use ($newServer, &$events): array {
    return (new HttpServer($newServer()))->exchange('POST', '/mcp', $headers, json_encode($frame),
        static function ($event) use (&$events) { $events[] = $event; });
};
$legacyHeaders = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
[$status, $reply] = $legacyPost(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => [
    'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(),
    'clientInfo' => ['name' => 'legacy', 'version' => '1'],
]], $legacyHeaders);
check($status === 200 && json_decode($reply)->result->protocolVersion === Server::LEGACY_VERSION, 'Legacy initialize');
$legacyHeaders['Mcp-Protocol-Version'] = Server::LEGACY_VERSION;
$initialized = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];
check($legacyPost($initialized, $legacyHeaders) === [202, ''], 'Legacy initialized notification');
$list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
[$status, $reply] = $legacyPost($list, $legacyHeaders);
check($status === 200 && json_decode($reply)->result->tools[0]->name === 'echo', 'Legacy tools/list on a fresh server');
$events = [];
$call = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
    'params' => ['name' => 'echo', 'arguments' => ['nested' => ['label' => 'x']]]];
[$status, $reply] = $legacyPost($call, $legacyHeaders);
check($status === 200 && $calls === 2 && count($events) === 2 && str_contains($events[1], '"label":"x"'),
    'Legacy tools/call without Mcp-Name or mirrored parameter headers');
foreach ([null, '2025-06-18', NativeProtocol::version()] as $bad) {
    $h = $legacyHeaders;
    if ($bad === null) { unset($h['Mcp-Protocol-Version']); } else { $h['Mcp-Protocol-Version'] = $bad; }
    [$status, $reply] = $legacyPost($list, $h);
    check($status === 400 && json_decode($reply)->error->code === -32022, 'Legacy request without the agreed version');
}
[$status, $reply] = $legacyPost(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ping'], $legacyHeaders);
check($status === 200 && str_contains($reply, '"result":{}'), 'Legacy ping');
$missing = ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'missing', 'arguments' => new stdClass()]];
[$status, $reply] = $legacyPost($missing, $legacyHeaders);
check($status === 200 && isset(json_decode($reply)->error), 'Legacy JSON-RPC errors travel in a 200');
$discover = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'server/discover'];
[$status, $reply] = $legacyPost($discover, $legacyHeaders);
check($status === 200 && json_decode($reply)->error->code === -32602, 'Discovery requires the modern envelope');
echo "Streamable HTTP routing, origin, headers, status, SSE and 2025-11-25 clients passed\n";
