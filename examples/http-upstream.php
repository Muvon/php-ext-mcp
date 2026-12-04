<?php

declare(strict_types=1);

use Mcp\Gateway;
use Mcp\StdioServer;

require __DIR__ . '/../vendor/autoload.php';

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php http-upstream.php https://upstream.example/mcp\n");
    exit(64);
}
$url = $argv[1];
$gateway = Gateway::http($url);
StdioServer::run($gateway->handle(...));
