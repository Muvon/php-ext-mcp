<?php

declare(strict_types=1);

// Scripted peer for cases deliberately absent from the stock SDK fixture.
$scenario = $argv[1];
while (($line = fgets(STDIN)) !== false) {
    $r = json_decode($line, flags: JSON_THROW_ON_ERROR);
    if (!property_exists($r, 'id')) {
        continue;
    }
    $reply = ['jsonrpc' => '2.0', 'id' => $r->id];
    $res = ['resultType' => 'complete'];
    $cache = ['ttlMs' => 0, 'cacheScope' => 'private'];
    if ($r->method === 'server/discover') {
        if ($scenario === 'legacy') {
            $reply['error'] = ['code' => -32601, 'message' => 'No discover'];
        } else {
            $res += ['supportedVersions' => ['2026-07-28'], 'capabilities' => (object) []] + $cache;
        }
    } elseif ($r->method === 'initialize') {
        $res = ['capabilities' => (object) [], 'protocolVersion' => '2025-11-25', 'serverInfo' => ['name'=>'old','version'=>'1']];
    } elseif ($r->method === 'subscriptions/listen') {
        $key = 'io.modelcontextprotocol/subscriptionId';
        foreach ([
            ['notifications/tools/list_changed', ['_meta' => [$key => 'unrelated']]],
            ['notifications/subscriptions/acknowledged', ['_meta' => [$key => $r->id], 'notifications' => $r->params->notifications]],
            ['notifications/tools/list_changed', ['_meta' => [$key => $r->id]]],
        ] as [$method, $params]) {
            echo json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params]), "\n";
        }
        $res['_meta'] = [$key => $r->id];
    } elseif ($scenario === 'mismatch') {
        $reply['id'] = (string) $r->id; // not equivalent to the integer id
    } elseif ($scenario === 'timeout') {
        sleep(5);
    } elseif ($r->method === 'tools/call' && !isset($r->params->inputResponses)) {
        $res = ['resultType' => 'input_required', 'requestState' => 'opaque/0+',
            'inputRequests' => (object) ['r' => ['method' => 'roots/list']]];
    } elseif ($r->method === 'tools/call') {
        $res += ['content' => [], 'structuredContent' => [
            $r->params->requestState, $r->params->inputResponses->r->roots, $r->params->name,
        ]];
    } elseif ($r->method === 'tools/list') {
        $res += ['tools' => []] + $cache;
    }
    if (!isset($reply['error'])) {
        $reply['result'] = $res;
    }
    echo json_encode($reply, JSON_THROW_ON_ERROR), "\n";
    fflush(STDOUT);
}
