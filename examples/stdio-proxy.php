<?php

declare(strict_types=1);

// A transparent, single-upstream stdio relay. The command comes from the
// operator, never from an MCP request. stdout belongs exclusively to MCP.
$command = array_slice($argv, 1);
if ($command === []) {
    fwrite(STDERR, "Usage: php stdio-proxy.php PROGRAM [ARG ...]\n");
    exit(64);
}

// Pass the descriptors themselves: neither direction waits for a PHP read
// loop, and no JSON decoding changes ids, empty objects or extension fields.
$upstream = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
if ($upstream === false) {
    fwrite(STDERR, "Cannot start upstream MCP server\n");
    exit(1);
}
$status = proc_close($upstream);
exit($status < 0 ? 1 : $status);
