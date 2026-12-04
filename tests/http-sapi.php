<?php

declare(strict_types=1);

// Exercise the public no-Swoole front controller under the PHP built-in SAPI.
$root = dirname(__DIR__);
$proc = proc_open([PHP_BINARY, '-n', '-d', 'extension=' . getenv('MCP_EXTENSION'),
    '-S', '127.0.0.1:0', "$root/examples/http.php"], [0 => STDIN, 1 => STDOUT, 2 => ['pipe', 'w']], $pipes);
try {
    stream_set_timeout($pipes[2], 4);
    $line = fgets($pipes[2]);
    if (!is_string($line) || !preg_match('#http://127\.0\.0\.1:[1-9][0-9]*#', $line, $matches)) {
        throw new RuntimeException('HTTP SAPI did not start: ' . $line);
    }
    $sdk = proc_open([getenv('MCP_SDK_PEER'), 'http', $matches[0] . '/mcp'], [STDIN, STDOUT, STDERR], $unused);
    if (proc_close($sdk) !== 0) {
        throw new RuntimeException('Independent RMCP client rejected plain PHP HTTP server');
    }
} finally {
    proc_terminate($proc);
    stream_copy_to_stream($pipes[2], STDERR);
    fclose($pipes[2]);
    proc_close($proc);
}
echo "Plain PHP HTTP front controller passed independent SDK interoperability\n";
