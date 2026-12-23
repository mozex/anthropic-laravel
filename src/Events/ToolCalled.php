<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Events;

/**
 * A tool runner answered one of Claude's tool calls, in a message or in a Managed Agents session (`$sessionId`): the connection's name, the `tool_use` block's name, ID, toolset
 * name (a computer or browser toolset member's) and input, the `tool_result` it sent, and whether that was an error (a
 * `ToolError`, an input the schema rejected, a call to a tool the runner doesn't have, an exception the runner caught
 * and reported, a toolset's refusal or its member's exception, which the toolset answers itself and nobody reports, or
 * a toolset's call skipped after an earlier one failed).
 */
class ToolCalled
{
    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $result
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $name,
        public readonly string $toolUseId,
        public readonly ?string $toolsetName,
        public readonly array $input,
        public readonly array $result,
        public readonly bool $isError,
        public readonly ?string $sessionId = null,
    ) {}
}
