<?php

declare(strict_types=1);

use Mcp\Server;
use Mcp\StdioServer;

require __DIR__ . '/../bootstrap.php';
$server = new Server('php-fixture', '1.0.0');
$server->tool((object) ['name' => 'echo', 'inputSchema' => (object) ['type' => 'object']],
    static fn (object $params): object => (object) ['content' => [], 'structuredContent' => $params->arguments]);
StdioServer::run($server->handle(...));
