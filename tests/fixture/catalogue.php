<?php

declare(strict_types=1);

use Mcp\Server;
use Mcp\StdioServer;

require __DIR__ . '/../bootstrap.php';
$server = new Server('catalogue', '1', (object) [
    'resources' => new stdClass(), 'prompts' => new stdClass(), 'completions' => new stdClass(),
]);
$complete = ['resultType' => 'complete'];
$cacheable = $complete + ['ttlMs' => 100, 'cacheScope' => 'private'];
$server->on('resources/list', static fn ($p) => $cacheable + (isset($p->cursor)
    ? ['resources' => []]
    : ['resources' => [['uri' => 'test://example', 'name' => 'example']], 'nextCursor' => 'opaque:01']));
$server->on('resources/read', static fn ($p) => $cacheable + ['contents' => [['uri' => $p->uri, 'text' => 'hello']]]);
$server->on('resources/templates/list', static fn () => $cacheable + [
    'resourceTemplates' => [['name' => 'user', 'uriTemplate' => 'test://users/{id}']],
]);
$server->on('prompts/list', static fn () => $cacheable + ['prompts' => [['name' => 'welcome']]]);
$server->on('prompts/get', static fn ($p) => $complete + ['messages' => [['role' => 'user',
    'content' => ['type' => 'text', 'text' => $p->arguments->name]]]]);
$server->on('completion/complete', static fn ($p) => $complete + ['completion' => ['values' => [$p->argument->value . '!']]]);
$server->on('custom/reflect', static fn ($p) => $complete + ['received' => $p->custom]);
$server->on('subscriptions/listen', static function (object $params, callable $emit, int|string $id): array {
    $meta = (object) ['io.modelcontextprotocol/subscriptionId' => $id];
    $emit('notifications/subscriptions/acknowledged', (object) ['_meta' => $meta, 'notifications' => $params->notifications]);
    return ['resultType' => 'complete', '_meta' => $meta];
});
StdioServer::run($server->handle(...));
