<?php

declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/bootstrap.php';
// Discover, schema lookup and tool call are all forwarded over real HTTP. The
// HTTP fixture rejects the call unless the upstream SDK mirrored its parameter.
$proc = proc_open([PHP_BINARY, '-n', '-d', 'display_errors=stderr', __DIR__ . '/fixture/http-wire.php', 'gateway'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
try {
    stream_set_timeout($pipes[1], 5);
    $uri = 'http://' . trim(fgets($pipes[1])) . '/mcp';
    $c = Client::stdio([PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'extension=' . getenv('MCP_EXTENSION'),
        __DIR__ . '/fixture/http-upstream.php', $uri], timeout: 5);
    $events = [];
    $r = $c->request('tools/call', (object) ['name' => 'echo', 'arguments' => (object) ['tenant' => ' café'],
        '_meta' => (object) ['progressToken' => 'p']], static function ($e) use (&$events) { $events[] = $e; });
    if ($r->structuredContent !== 'scalar' || count($events) !== 1 || $events[0]->params->progressToken !== 'p') {
        throw new RuntimeException('Streamable HTTP upstream bridge lost result/progress');
    }
    $c->close();
} finally {
    fclose($pipes[1]);
    $status = proc_close($proc);
}
if ($status !== 0) {
    throw new RuntimeException("Upstream exited $status");
}
echo "stdio → Streamable HTTP gateway with mirrored tool headers passed\n";
