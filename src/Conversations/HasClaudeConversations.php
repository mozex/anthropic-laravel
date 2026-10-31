<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Conversations;

use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * For a model that owns conversations with Claude, such as a user or a team.
 */
trait HasClaudeConversations
{
    /**
     * @return MorphMany<Conversation, $this>
     */
    public function claudeConversations(): MorphMany
    {
        return $this->morphMany(Conversation::class, 'owner');
    }

    /**
     * Starts a conversation this model owns.
     *
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages` as the start of the history
     * @param  string  $mode  `Conversation::REPLAY` (each turn sends the whole history) or `Conversation::THREAD`
     */
    public function startClaudeConversation(array $parameters, string $mode = Conversation::REPLAY, ?string $connection = null): Conversation
    {
        return Conversation::start($parameters, $this, $mode, $connection);
    }
}
