<?php

declare(strict_types=1);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$proxy = __DIR__ . '/../examples/stdio-proxy.php';
$fixture = <<<'FIXTURE'
    fwrite(STDERR, $argv[1]);
    fwrite(STDOUT, "ready\n");
    while (($line = fgets(STDIN)) !== false) {
        fwrite(STDOUT, $line);
    }
    exit(23);
    FIXTURE;
$argument = 'spaces; $(not a shell)';
$process = proc_open(
    [PHP_BINARY, '-n', $proxy, PHP_BINARY, '-n', '-r', $fixture, '--', $argument],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $pipes,
);
check(is_resource($process), 'start failed');
try {
    // An unsolicited frame must arrive while downstream stdin is still open.
    stream_set_timeout($pipes[1], 3);
    check(fgets($pipes[1]) === "ready\n", 'upstream output blocked on downstream input');
    foreach ([
        '{"jsonrpc":"2.0","id":"01","method":"tools/call","params":{"arguments":{},"name":"test"}}',
        '{"jsonrpc":"2.0","method":"notifications/progress","params":{"progressToken":0,"progress":1}}',
        '{"jsonrpc":"2.0","id":"01","result":{"resultType":"input_required","requestState":"opaque"}}',
        '{"jsonrpc":"2.0","id":0,"error":{"code":-32602,"message":"bad input","data":[]}}',
    ] as $frame) {
        $wire = $frame . "\n";
        check(fwrite($pipes[0], $wire) === strlen($wire), 'write failed');
        check(fgets($pipes[1]) === $wire, 'frame changed or lost');
    }
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($process);
}
check($stderr === $argument, 'stderr or argv changed');
check($exit === 23, 'exit status changed');
echo "stdio relay passed\n";
