<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Conversations;

use Anthropic\Laravel\Casts\AsClaudeContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a stored conversation (`anthropic_conversation_messages`), at its `position`: its `content` as the
 * exact JSON text the API takes back, its other keys in `extra` (a system message's `clear_at` and `output_config`), and
 * for a reply the rest of the response in `response`, its ID, model and stop reason beside it. `partial` marks a reply
 * whose stream ended early, or that ran out of tokens on a tool call.
 *
 * @property int $conversation_id
 * @property int $position
 * @property string $role
 * @property mixed $content
 * @property mixed $extra
 * @property mixed $response
 * @property bool $partial
 * @property string|null $response_id
 * @property string|null $model
 * @property string|null $stop_reason
 * @property int $turn
 */
class ConversationMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'anthropic_conversation_messages';

    /**
     * The package's own columns; one the app adds, a rating say, can be filled.
     */
    protected $guarded = ['id', 'conversation_id', 'position', 'role', 'content', 'extra', 'response', 'partial', 'response_id', 'model', 'stop_reason', 'turn', 'created_at'];

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content' => AsClaudeContent::class,
            'extra' => AsClaudeContent::class,
            'response' => AsClaudeContent::class,
            'partial' => 'boolean',
            'position' => 'integer',
            'turn' => 'integer',
        ];
    }
}
