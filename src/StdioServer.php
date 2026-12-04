<?php

declare(strict_types=1);

namespace Mcp;

use RuntimeException;

/** Sequential CLI host. stdout is reserved exclusively for MCP. */
final class StdioServer
{
    private const int LIMIT = 16 * 1024 * 1024;

    public static function run(callable $handle): void
    {
        $send = static function (string $frame): void {
            if (str_contains($frame, "\n") || strlen($frame) > self::LIMIT) {
                throw new RuntimeException('Invalid outbound stdio frame');
            }
            $wire = $frame . "\n";
            for ($n = 0, $length = strlen($wire); $n < $length; $n += $written) {
                $written = fwrite(STDOUT, substr($wire, $n));
                if (!$written) {
                    throw new RuntimeException('MCP stdout closed');
                }
            }
            fflush(STDOUT);
        };
        while (($line = fgets(STDIN, self::LIMIT + 2)) !== false) {
            if (!str_ends_with($line, "\n")) {
                throw new RuntimeException('Oversized or unterminated stdio frame');
            }
            $reply = $handle(rtrim($line, "\r\n"), $send);
            if ($reply !== null) {
                $send($reply);
            }
        }
    }
}
