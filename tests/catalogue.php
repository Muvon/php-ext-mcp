<?php

declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/bootstrap.php';
$c = Client::stdio([PHP_BINARY, '-n', '-d', 'extension=' . getenv('MCP_EXTENSION'), __DIR__ . '/fixture/catalogue.php']);
try {
    $page = $c->listResources();
    $uri = $page->resources[0]->uri;
    if ($c->listResources($page->nextCursor)->resources !== [] || $c->readResource($uri)->contents[0]->text !== 'hello'
        || $c->listResourceTemplates()->resourceTemplates[0]->uriTemplate !== 'test://users/{id}') {
        throw new RuntimeException('Resource catalogue');
    }
    $name = $c->listPrompts()->prompts[0]->name;
    if ($c->getPrompt($name, (object) ['name' => 'Pat'])->messages[0]->content->text !== 'Pat'
        || $c->complete((object) ['type' => 'ref/prompt', 'name' => $name],
            (object) ['name' => 'name', 'value' => 'P'])->completion->values !== ['P!']) {
        throw new RuntimeException('Prompt/completion dispatch');
    }
    if ($c->request('custom/reflect', (object) ['custom' => '00'])->received !== '00') {
        throw new RuntimeException('Extension dispatch');
    }
    $events = [];
    $c->listen((object) ['toolsListChanged' => true], static function ($e) use (&$events) { $events[] = $e->method; });
    if ($events !== ['notifications/subscriptions/acknowledged']) {
        throw new RuntimeException('Missing subscription acknowledgement');
    }
} finally {
    $c->close();
}
echo "Resources, pagination, templates, prompts, completion and extension RPCs passed\n";
