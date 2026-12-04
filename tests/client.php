<?php

declare(strict_types=1);

use Mcp\Client;
use Mcp\Gateway;
use Mcp\NativeProtocol;
use Mcp\RpcError;

require __DIR__ . '/bootstrap.php';
function must(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
$peer = getenv('MCP_SDK_PEER') ?: __DIR__ . '/../target/debug/examples/sdk-peer';
$argv = [$peer, 'server'];
$c = Client::stdio($argv, timeout: 5);
must($c->version === '2026-07-28', 'discovery');
must($c->listTools()->tools[0]->name === 'echo', 'SDK tool declaration');
$result = $c->callTool('echo', (object) ['nested' => (object) [], 'list' => []]);
must(!$result->isError && $result->type === 'complete', 'tool success');
must($result->structuredContent->nested == new stdClass() && $result->structuredContent->list === [], 'object/list preservation');
$progress = [];
$c->request('tools/call', (object) [
    'name' => 'echo', 'arguments' => (object) [], '_meta' => (object) ['progressToken' => 0],
], static function (object $event) use (&$progress): void {
    $progress[] = $event;
});
must(count($progress) === 1 && $progress[0]->params->progressToken === 0, 'progress before response');
try {
    $c->callTool('missing');
    throw new RuntimeException('expected JSON-RPC error');
} catch (RpcError $e) {
    must($e->getCode() === -32602, 'error code');
}
must($c->listTools()->tools !== [], 'valid after protocol error');
$c->close();

$c = Client::stdio($argv, legacy: true);
must($c->version === '2025-11-25' && $c->listTools()->tools[0]->name === 'echo', 'legacy initialization');
$c->close();

$gateway = Gateway::stdio($argv, timeout: 5);
$req = (object) [
    'jsonrpc' => '2.0', 'id' => '0', 'method' => 'tools/call',
    'params' => (object) [
        'name' => 'echo', 'arguments' => (object) ['value' => "x\ny"],
        '_meta' => (object) [
            'io.modelcontextprotocol/protocolVersion' => NativeProtocol::version(),
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            'progressToken' => 'p',
        ],
    ],
];
$events = [];
$res = $gateway->handle(json_encode($req, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), static function (string $json) use (&$events): void {
    $events[] = json_decode($json, flags: JSON_THROW_ON_ERROR);
});
$res = json_decode($res, flags: JSON_THROW_ON_ERROR);
must($res->id === '0' && $res->result->structuredContent->value === "x\ny", 'gateway wire response');
must(count($events) === 1 && $events[0]->method === 'notifications/progress', 'gateway notification');
echo "SDK client, legacy, errors, progress and gateway passed\n";
