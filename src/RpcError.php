<?php

declare(strict_types=1);

namespace Mcp;

use RuntimeException;

/** A JSON-RPC error raised by a handler or by protocol validation. */
class RpcError extends RuntimeException
{
    public function __construct(int $code, string $message, public readonly mixed $data = null)
    {
        parent::__construct($message, $code);
    }
}
