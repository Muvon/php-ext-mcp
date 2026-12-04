<?php

declare(strict_types=1);

use Mcp\Server;
use Mcp\StdioServer;

require __DIR__ . '/../vendor/autoload.php';

$server = new Server('php-echo', '1.0.0');
$server->tool((object) [
    'name' => 'echo',
    'description' => 'Return the supplied arguments.',
    'inputSchema' => (object) ['type' => 'object'],
], static fn (object $params): object => (object) [
    'content' => [],
    'structuredContent' => $params->arguments ?? new stdClass(),
]);
StdioServer::run($server->handle(...));
