<?php

declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/bootstrap.php';
$proc = proc_open([PHP_BINARY, '-n', '-d', 'display_errors=stderr', __DIR__ . '/fixture/http-wire.php'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
try {
    stream_set_timeout($pipes[1], 5);
    $host = trim(fgets($pipes[1]));
    $c = Client::http("http://$host/mcp", timeout: 4);
    // Intentionally skip listTools: a direct call must still send its schema-bound header.
    $events = [];
    $r = $c->request('tools/call', (object) ['name' => 'echo', 'arguments' => (object) ['tenant' => ' café'], '_meta' => (object) ['progressToken' => 'p']],
        static function (object $event) use (&$events): void { $events[] = $event; });
    if ($r->structuredContent !== 'scalar' || count($events) !== 1 || $events[0]->params->progressToken !== 'p') {
        throw new RuntimeException('Lost HTTP/SSE result or notification');
    }
    $c->close();
} finally {
    fclose($pipes[1]);
    $code = proc_close($proc);
}
if ($code !== 0) {
    throw new RuntimeException("HTTP fixture failed: $code");
}
echo "HTTP client request headers, JSON and SSE passed\n";
