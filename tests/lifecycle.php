<?php

declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/bootstrap.php';
$peer = static fn (string $scenario) => [PHP_BINARY, '-n', __DIR__ . '/fixture/scenarios.php', $scenario];
$c = Client::stdio($peer('legacy'));
if ($c->version !== '2025-11-25' || $c->listTools()->tools !== []) {
    throw new RuntimeException('Failed version negotiation');
}
$c->close();
$c = Client::stdio($peer('mrtr'), capabilities: (object) ['roots' => new stdClass()]);
$params = (object) ['name' => 'inspect', 'arguments' => new stdClass()];
$result = $c->requestWithInput('tools/call', $params, static function (object $request, string $key): object {
    if ($request->method !== 'roots/list' || $key !== 'r') {
        throw new RuntimeException('Unexpected input request');
    }
    return (object) ['roots' => []]; // application explicitly releases no roots
});
if ($result->structuredContent !== ['opaque/0+', [], 'inspect'] || isset($params->requestState)) {
    throw new RuntimeException('MRTR state, response, or original parameters changed');
}
$c->close();

$c = Client::stdio($peer('subscription'));
$events = [];
$c->listen((object) ['toolsListChanged' => true], static function ($event) use (&$events) { $events[] = $event->method; });
if ($events !== ['notifications/subscriptions/acknowledged', 'notifications/tools/list_changed']) {
    throw new RuntimeException('Subscription association or acknowledgement order');
}
$c->close();

foreach (['mismatch', 'timeout'] as $scenario) {
    $c = Client::stdio($peer($scenario), timeout: 0.5);
    try {
        $c->listTools();
    } catch (Throwable $e) {
        if (!str_contains(strtolower($e->getMessage()), $scenario === 'timeout' ? 'timed out' : 'mismatch')) {
            throw $e;
        }
        continue;
    }
    throw new RuntimeException("Expected $scenario to fail closed");
}
echo "Negotiation, MRTR, response IDs and timeout passed\n";
