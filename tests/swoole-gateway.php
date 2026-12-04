<?php

declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/bootstrap.php';
$host = proc_open([PHP_BINARY, '-n', '-d', 'extension=' . getenv('MCP_EXTENSION'),
    '-d', 'extension=' . getenv('SWOOLE_SO'), __DIR__ . '/fixture/swoole-gateway.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
try {
    stream_set_timeout($pipes[1], 5);
    $uri = trim(fgets($pipes[1]) ?: '');
    if (!preg_match('#^http://127\.0\.0\.1:[1-9][0-9]*/mcp$#D', $uri)) {
        throw new RuntimeException("Gateway did not report its listening address: $uri");
    }
    $sdk = proc_open([getenv('MCP_SDK_PEER'), 'http', $uri], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $unused);
    if (proc_close($sdk) !== 0) {
        throw new RuntimeException('Independent RMCP HTTP client failed');
    }
    $client = Client::http($uri, timeout: 5);
    $events = [];
    $reply = $client->request('tools/call', (object) ['name' => 'echo', 'arguments' => (object) ['n' => 7],
        '_meta' => (object) ['progressToken' => 'p']], static function ($event) use (&$events) { $events[] = $event; });
    if ($reply->structuredContent->n !== 7 || count($events) !== 1 || $events[0]->params->progressToken !== 'p') {
        throw new RuntimeException('HTTP gateway lost response or progress association');
    }
    $client->close();
} finally {
    proc_terminate($host);
    fclose($pipes[1]);
    proc_close($host);
}
echo "Live Swoole HTTP → stdio gateway passed with independent RMCP peer and SSE progress\n";
