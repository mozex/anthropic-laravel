<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Events;

/**
 * An agent's tool call waits for someone the queued session tool runner (`Sessions\RunSessionTools`) can't stand in for: a
 * person, when `$needsConfirmation` (send their `user.tool_confirmation`, then dispatch the job again), or whoever has a tool the
 * job doesn't, such as one whose name is misspelt. Dispatched once per call
 * and reason, so one that a person allowed and nobody has the tool for comes twice; when a listener throws, up to three times.
 * `$call` is the event (`id`, `name`, `input`).
 */
class SessionCallWaiting
{
    /**
     * @param  array<string, mixed>  $call
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $sessionId,
        public readonly array $call,
        public readonly bool $needsConfirmation,
    ) {}
}
