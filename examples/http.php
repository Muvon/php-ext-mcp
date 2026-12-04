<?php

declare(strict_types=1);

use Mcp\HttpServer;
use Mcp\Server;

require __DIR__ . '/../vendor/autoload.php';

// Plain PHP front controller (no Swoole). For development:
// php -S 127.0.0.1:8080 examples/http.php
$app = new Server('php-echo', '1.0.0');
$app->tool((object) ['name' => 'echo', 'inputSchema' => (object) ['type' => 'object']],
    static fn (object $params) => (object) ['structuredContent' => $params->arguments ?? new stdClass()]);
$endpoint = new HttpServer($app);
[$status, $body] = $endpoint->exchange(
    $_SERVER['REQUEST_METHOD'], parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), getallheaders(),
    file_get_contents('php://input', length: 16 * 1024 * 1024 + 1),
    static function (string $event): void {
        if (!headers_sent()) {
            header('Content-Type: text/event-stream');
            header('X-Accel-Buffering: no');
            header('Cache-Control: no-store');
        }
        echo $event;
        flush();
        if (connection_aborted()) {
            throw new RuntimeException('Client disconnected');
        }
    },
);
if (!headers_sent()) {
    http_response_code($status);
    if ($body !== '') {
        header('Content-Type: application/json');
    } elseif ($status === 405) {
        header('Allow: POST');
    }
}
echo $body;
