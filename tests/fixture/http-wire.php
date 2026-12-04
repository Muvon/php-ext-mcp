<?php

declare(strict_types=1);

// Independent, loopback-only, single-use HTTP fixture. Checks what the RMCP
// HTTP client actually put on the wire, including an SSE notification + result.
$socket = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($socket, false), "\n";
fflush(STDOUT);
$methods = ['server/discover', 'tools/list', 'tools/call'];
if (($argv[1] ?? '') === 'gateway') {
    array_unshift($methods, 'server/discover'); // a new upstream connection per downstream request
}
foreach ($methods as $method) {
    $peer = stream_socket_accept($socket, 5) ?: throw new RuntimeException('Missing HTTP connection');
    stream_set_timeout($peer, 4);
    if (trim(fgets($peer)) !== 'POST /mcp HTTP/1.1') {
        throw new RuntimeException('Unexpected HTTP request line');
    }
    $headers = [];
    while (($line = fgets($peer)) !== false && trim($line) !== '') {
        [$k, $v] = explode(':', $line, 2);
        $headers[strtolower($k)] = trim($v);
    }
    $body = stream_get_contents($peer, (int) $headers['content-length']);
    $r = json_decode($body, flags: JSON_THROW_ON_ERROR);
    if ($r->method !== $method || ($headers['mcp-method'] ?? null) !== $method
        || ($headers['mcp-protocol-version'] ?? null) !== '2026-07-28'
        || isset($headers['authorization']) || isset($headers['mcp-session-id'])) {
        throw new RuntimeException("Expected $method observed $r->method: " . json_encode($headers));
    }
    $envelope = ['jsonrpc' => '2.0', 'id' => $r->id];
    if ($method === 'server/discover') {
        $type = 'application/json';
        $body = json_encode($envelope + ['result' => ['resultType' => 'complete', 'supportedVersions' => ['2026-07-28'],
            'capabilities' => ['tools' => (object) []], 'ttlMs' => 0, 'cacheScope' => 'private']]);
    } elseif ($method === 'tools/list') {
        $type = 'application/json';
        $schema = ['type' => 'object', 'properties' => ['tenant' => ['type' => 'string', 'x-mcp-header' => 'Tenant']]];
        $body = json_encode($envelope + ['result' => ['resultType' => 'complete',
            'tools' => [['name' => 'echo', 'inputSchema' => $schema]], 'ttlMs' => 0, 'cacheScope' => 'private']]);
    } else {
        if (($headers['mcp-param-tenant'] ?? null) !== '=?base64?' . base64_encode(' café') . '?=') {
            throw new RuntimeException('Missing mirrored tool parameter header');
        }
        if (($headers['mcp-name'] ?? null) !== 'echo') {
            throw new RuntimeException('Missing tool routing name');
        }
        $type = 'text/event-stream';
        $progress = ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => 'p', 'progress' => 1]];
        $result = $envelope + ['result' => ['resultType' => 'complete', 'content' => [], 'structuredContent' => 'scalar']];
        $body = "event: message\ndata: " . json_encode($progress) . "\n\nevent: message\ndata: " . json_encode($result) . "\n\n";
    }
    fwrite($peer, "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
    fclose($peer);
}
