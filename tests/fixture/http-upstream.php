<?php

declare(strict_types=1);

use Mcp\Gateway;
use Mcp\StdioServer;

require __DIR__ . '/../bootstrap.php';
$gateway = Gateway::http($argv[1]);
StdioServer::run($gateway->handle(...));
