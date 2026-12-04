<?php

declare(strict_types=1);

use Mcp\Gateway;
use Mcp\HttpServer;
use Swoole\Http\Server;

require __DIR__ . '/../bootstrap.php';
$host = new Server('127.0.0.1', 0, SWOOLE_BASE);
$host->set(['worker_num' => 1, 'enable_coroutine' => true, 'log_file' => '/dev/stderr']);
$host->on('workerStart', static function (Server $s) {
    fwrite(STDOUT, "http://127.0.0.1:{$s->port}/mcp\n");
    fflush(STDOUT);
});
$gateway = Gateway::stdio([getenv('MCP_SDK_PEER'), 'server']);
$host->on('request', new HttpServer($gateway));
$host->start();
