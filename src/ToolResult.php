<?php

declare(strict_types=1);

namespace Mcp;

use stdClass;
use UnexpectedValueException;

/** MCP execution errors are results, not JSON-RPC exceptions. */
final readonly class ToolResult
{
    public string $type;
    public bool $isError;
    public array $content;
    public mixed $structuredContent;

    public function __construct(public stdClass $raw)
    {
        $this->type = $raw->resultType ?? 'complete'; // legacy omits resultType
        $this->isError = $raw->isError ?? false;
        $this->content = $raw->content ?? [];
        $this->structuredContent = $raw->structuredContent ?? null;
        if (!array_is_list($this->content)) {
            throw new UnexpectedValueException('Expected a list of MCP content blocks');
        }
    }
}
