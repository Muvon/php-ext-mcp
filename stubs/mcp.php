<?php

declare(strict_types=1);

namespace Mcp;

// For IDEs only. Never autoload this file.
final class NativeProtocol
{
    public static function version(): string {}
    public static function validateClientMessage(string $json): void {}
    public static function validateServerMessage(string $json): void {}
}

final class NativeTransport
{
    /** @param list<string> $argv */
    public static function stdio(array $argv): self {}
    public static function http(string $url, #[\SensitiveParameter] ?string $token = null): self {}
    public function descriptor(): int {}
    public function send(string $json): void {}
    public function receive(int $timeout_ms): ?string {}
    public function close(): void {}
}
