<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Events;

/**
 * The queued session tool runner (`Sessions\RunSessionTools`) is done with a session, and nobody answers its calls until the job
 * is dispatched again. `$endedBy` is `idle` (the agent's turn ended, `$stopReason` says why), `requires_action` (the calls in
 * `$waiting` wait for someone else), `terminated` (the session is over), `timeout` (the job's `$until` passed) or `failed`.
 */
class SessionToolsEnded
{
    /**
     * @param  list<array<string, mixed>>  $waiting  the calls left, as events; none on `failed`, which can't ask
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $sessionId,
        public readonly string $endedBy,
        public readonly ?string $stopReason,
        public readonly array $waiting,
    ) {}
}
