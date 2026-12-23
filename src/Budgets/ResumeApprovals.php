<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Budgets;

use Anthropic\Resumption\PausedTurn;
use Closure;

/**
 * The enforced budgets' say before a paused turn is resumed, asked once for each resume: a retry of the request it let
 * through isn't refused, though a budget ran out meanwhile, since the reply paid for so far would be lost with it.
 *
 * @internal
 */
class ResumeApprovals
{
    /**
     * How many approvals are kept, for a client that lives as long as its worker.
     */
    private const KEPT = 50;

    /**
     * @var list<string>
     */
    private array $approved = [];

    public function allows(PausedTurn $turn): bool
    {
        if (! Budget::allowAnother($turn)) {
            return false;
        }

        $token = self::token($turn->parameters);

        if ($token !== null) {
            $this->approved = array_slice([...$this->approved, hash('xxh128', $token)], -self::KEPT);
        }

        return true;
    }

    /**
     * Whether a request's body, read only when there's an approval to look for, resumes a turn this let through.
     *
     * @param  Closure(): (array<array-key, mixed>|null)  $body
     */
    public function covers(Closure $body): bool
    {
        $token = $this->approved === [] ? null : self::token($body() ?? []);

        return $token !== null && in_array(hash('xxh128', $token), $this->approved, true);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private static function token(array $body): ?string
    {
        $resumption = $body['resumption'] ?? null;
        $token = is_array($resumption) ? $resumption['token'] ?? null : null;

        return is_string($token) ? $token : null;
    }
}
