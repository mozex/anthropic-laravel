<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Exceptions;

use RuntimeException;

/**
 * A stored conversation took another turn while this one ran (its lock had expired), so this turn's messages weren't
 * written. The request was made, and billed.
 */
class ConversationChanged extends RuntimeException
{
    public static function during(int|string $conversation): self
    {
        return new self("The conversation [{$conversation}] took another turn while this one ran, so this turn wasn't stored, though its request was made: raise anthropic.conversations.lock_seconds above the longest turn.");
    }
}
