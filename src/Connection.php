<?php

declare(strict_types=1);

namespace Mcp;

use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\System;
use Throwable;

/** One reader/owner. Create inside the worker, not in a pre-fork master. */
final class Connection
{
    private array $buffered = [];
    private bool $closed = false;

    public function __construct(private readonly NativeTransport $transport)
    {
    }

    public function send(string $json, float $deadline): void
    {
        try {
            $this->transport->send($json);
            // An empty internal event acknowledges a completed write, never a
            // wire frame. A fast peer may already have sent us a notification.
            while (($frame = $this->next($deadline)) !== '') {
                if (count($this->buffered) >= 16) {
                    throw new RuntimeException('Peer flooded the connection before send completed');
                }
                $this->buffered[] = $frame;
            }
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function receive(float $deadline): string
    {
        return $this->buffered === [] ? $this->next($deadline) : array_shift($this->buffered);
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->transport->close();
        }
    }

    public static function deadline(float $timeout): float
    {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 86400) {
            throw new \InvalidArgumentException('Timeout must be in (0, 86400] seconds');
        }
        return hrtime(true) / 1e9 + $timeout;
    }

    private function next(float $deadline): string
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($this->closed || $remaining <= 0) {
            throw new RuntimeException($this->closed ? 'MCP connection closed' : 'MCP deadline exceeded');
        }
        $ms = (int) ceil($remaining * 1000);
        if (extension_loaded('swoole') && Coroutine::getCid() >= 0) {
            if (System::waitEvent($this->transport->descriptor(), SWOOLE_EVENT_READ, $remaining) === false) {
                throw new RuntimeException('MCP coroutine wait failed or timed out');
            }
            $ms = 0; // the reactor observed readability; never block the worker
        }
        return $this->transport->receive($ms) ?? throw new RuntimeException('MCP peer disconnected');
    }
}
