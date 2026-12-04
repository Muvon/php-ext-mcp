<?php

declare(strict_types=1);

use Mcp\Gateway;
use Mcp\HttpServer;
use Mcp\Server;
use Swoole\Http\Server as Host;

require __DIR__ . '/../vendor/autoload.php';

// Optional CLI arguments are the operator-selected stdio server, never supplied by a client.
$upstream = array_slice($argv, 1);
if ($upstream !== []) {
    $app = Gateway::stdio($upstream);
} else {
    $app = new Server('php-echo', '1.0.0');
    $app->tool((object) ['name' => 'echo', 'inputSchema' => (object) ['type' => 'object']],
        static fn (object $params) => (object) ['content' => [], 'structuredContent' => $params->arguments ?? new stdClass()]);
}
$host = new Host('127.0.0.1', 8080);
$host->set(['enable_coroutine' => true, 'package_max_length' => 16 * 1024 * 1024]);
$host->on('request', new HttpServer($app));
$host->start();
