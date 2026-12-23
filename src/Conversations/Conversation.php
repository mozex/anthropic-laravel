<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Conversations;

use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Casts\AsClaudeContent;
use Anthropic\Laravel\Exceptions\ConversationChanged;
use Anthropic\Laravel\Resources\Messages;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Laravel\Threads\MessageThread;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\StreamResponse as ClientStreamResponse;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Throwable;

/**
 * A conversation with Claude kept in the database (`anthropic_conversations`, its messages in
 * `anthropic_conversation_messages`), every message as the exact JSON the API takes back, so a reply's thinking and its
 * signature, tool and server tool blocks and compaction replay as they came. In replay mode each turn sends the whole
 * history (every platform); in thread mode the API keeps it (the message threads beta), each turn sending only its new
 * messages, and the stored history is what a lost thread is sent again from.
 *
 * Each turn holds a lock on the conversation (`anthropic.conversations.lock_store`) and checks its `turn` as it writes,
 * so two turns at once never interleave: the second waits, and when a lock expired under a turn, the second of the two
 * to finish throws `ConversationChanged` without writing, its request made.
 *
 * @property int $id
 * @property string|null $anthropic_connection
 * @property string $mode
 * @property string $state
 * @property int $turn
 * @property int|null $forked_from_id
 * @property int|null $forked_at
 */
class Conversation extends Model
{
    use Prunable;

    /**
     * Each turn sends the whole history.
     */
    public const REPLAY = 'replay';

    /**
     * The API keeps the history between turns (the `message-threads-2026-08-12` beta).
     */
    public const THREAD = 'thread';

    /**
     * The stop reasons of a reply its exchange goes on from.
     */
    private const UNFINISHED = ['tool_use', 'pause_turn', 'compaction'];

    protected $table = 'anthropic_conversations';

    /**
     * The package's own columns, so `update($request->all())` can't move a conversation to another owner or connection;
     * a column the app adds can be filled.
     */
    protected $guarded = ['id', 'owner_type', 'owner_id', 'anthropic_connection', 'mode', 'state', 'turn', 'forked_from_id', 'forked_at', 'created_at', 'updated_at'];

    /**
     * The system prompt and the tools' definitions are in it, which a conversation returned as JSON would show the user.
     */
    protected $hidden = ['state'];

    /**
     * Starts a conversation: `$parameters` are `create()`'s fields, with `messages` as the start of its history.
     *
     * @param  array<string, mixed>  $parameters
     * @param  string  $mode  `REPLAY`, or `THREAD` for the API to keep the history
     * @param  string|null  $connection  the Anthropic connection its turns go through, the default one when null
     */
    public static function start(array $parameters, ?Model $owner = null, string $mode = self::REPLAY, ?string $connection = null): static
    {
        if (! in_array($mode, [self::REPLAY, self::THREAD], true)) {
            throw new InvalidArgumentException("A conversation's mode is replay or thread, [{$mode}] given.");
        }

        // a request the API can't thread goes on with the whole history, which the conversation keeps anyway
        $thread = self::resource($connection)->thread($parameters, continueUnthreaded: true);

        if ($mode === self::REPLAY) {
            $thread->stopThreading();
        }

        $state = $thread->toArray();
        // on the owner's database, where its `claudeConversations()` looks, unless the model has one of its own
        $database = static::query()->getModel()->getConnectionName() ?? $owner?->getConnectionName();
        $conversation = static::on($database)->make()->forceFill(['anthropic_connection' => $connection, 'mode' => $mode, 'turn' => 0, 'state' => self::stateText($state)]);

        if ($owner instanceof Model) {
            $conversation->owner()->associate($owner);
        }

        $conversation->getConnection()->transaction(function () use ($conversation, $state): void {
            $conversation->save();
            $conversation->insertMessages($state['messages'], 0);
        });

        return $conversation;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<ConversationMessage, $this>
     */
    public function messages(): HasMany
    {
        // named, since a subclass's own name would give another key
        return $this->hasMany(ConversationMessage::class, 'conversation_id')->orderBy('position');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function forkedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'forked_from_id');
    }

    /**
     * Sends a turn, `$message` (a user message's text, a message, or a list of them) after anything staged, and stores
     * it with its reply. A message Claude refuses isn't kept, and neither is an exchange that wasn't finished when it went,
     * such as the tool results a failed run left: sent again with every later turn, it would be refused each time.
     *
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters  fields of `create()` for this turn only
     */
    public function send(array|string|null $message = null, array $parameters = []): CreateResponse
    {
        return $this->turn(fn (MessageThread $thread): CreateResponse => $thread->send(self::message($message), $parameters), $message);
    }

    /**
     * Sends a turn as a stream, stored when the stream ends (with what arrived, when it ends early, unless an output format
     * or a strict tool holds the reply to a schema: then only the messages sent); the conversation stays locked until then.
     *
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters
     */
    public function stream(array|string|null $message = null, array $parameters = []): StreamResponse
    {
        return $this->turn(fn (MessageThread $thread, Closure $store): StreamResponse => $thread->sendStream(self::message($message), $parameters)->onEnd(fn (ClientStreamResponse $stream) => $store($stream->currentMessage())), $message, streamed: true);
    }

    /**
     * Runs the tool runner over the conversation until a reply makes no call, and stores every turn: `$message` first,
     * when given. A run that fails partway keeps the turns it finished, without a reply whose calls went unanswered;
     * run it again without a message to go on. A reply that never matched its schema (`schema_enforcement_failed`) isn't
     * kept: run again without a message when the run got another reply before it, else with its message again, which was
     * taken back. A run Claude refuses is taken back whole, as `send()` takes a refused message back. The tools' definitions
     * stay with the conversation, their handlers don't.
     *
     * @param  list<class-string|object|array<array-key, mixed>>  $tools
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters  fields of `create()` for this run only
     */
    public function runTools(array $tools, array|string|null $message = null, array $parameters = [], ?int $maxIterations = null): CreateResponse
    {
        return $this->turn(function (MessageThread $thread) use ($tools, $message, $parameters, $maxIterations): CreateResponse {
            // a thread keeps the system it was created with, so a run can't change it for itself alone
            if ($thread->isThreading() && array_key_exists('system', $parameters)) {
                throw new InvalidArgumentException('A threaded conversation keeps the system it started with: give it when the conversation starts.');
            }

            // the runner keeps its fields on the thread, so the run's own go back to what they were after it; the container
            // its replies ran in stays, as a reply's does
            $before = $thread->parameters();
            $own = array_diff_key($parameters, ['messages' => true, 'container' => true]);
            $unrun = $thread->fork();

            try {
                $reply = self::resource($this->anthropic_connection)
                    ->toolRunner([...$parameters, 'messages' => self::messageList($message)], $tools, $maxIterations, thread: $thread)
                    ->runUntilDone();
            } finally {
                $thread->update([...array_fill_keys(array_keys($own), null), ...array_intersect_key($before, $own)]);
            }

            // what Claude refused stays out of the history, or every later turn that sends it is refused too. Output that
            // never matched its schema costs the run its last reply alone: the calls it had answered ran, so its turns stay,
            // their results waiting for a run without a message; a run that had none takes its message back
            if ($reply->stop_reason === 'refusal' || (MessageThread::discards($reply) && ! $this->isNew($thread->lastMessage()))) {
                $thread->rewindTo($unrun);
            }

            return $reply;
        }, $message, keepsProgress: true);
    }

    /**
     * A new conversation with this one's fields and history, its first `$at` messages when given, which starts a new
     * thread on its first turn.
     */
    public function fork(?int $at = null): static
    {
        // from the row as stored: this model can hold counts a query added, or only some of its columns
        $stored = $this->newModelQuery()->whereKey($this->getKey())->useWritePdo()->firstOrFail();
        $state = $stored->thread()->fork($at)->toArray();
        $conversation = $stored->replicate(['state', 'turn'])->setConnection($this->getConnectionName());
        $conversation->setRelations(array_intersect_key($this->getRelations(), ['owner' => true]));
        $conversation->forceFill(['state' => self::stateText($state), 'turn' => 0, 'forked_from_id' => $this->getKey(), 'forked_at' => count($state['messages'])]);

        $conversation->getConnection()->transaction(function () use ($conversation, $state): void {
            $conversation->save();
            $conversation->insertMessages($state['messages'], 0);
        });

        return $conversation;
    }

    /**
     * The conversation as a message thread, rebuilt from its rows, over its connection.
     */
    public function thread(): MessageThread
    {
        $messages = implode(',', $this->storedEntries());
        $state = substr($this->freshState(), 0, -1).',"messages":['.$messages.']}';

        return self::resource($this->anthropic_connection)->thread(continueUnthreaded: true)->restore($state);
    }

    /**
     * The whole history, every reply as it came, each message in a request's shape. A request of your own takes
     * `thread()->parameters()['messages']`, without what the API refuses to get back.
     *
     * @return list<array<array-key, mixed>>
     */
    public function history(): array
    {
        return $this->thread()->messages();
    }

    /**
     * Conversations untouched for `anthropic.conversations.prune_after_days` (0, the default, keeps them all).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = config('anthropic.conversations.prune_after_days', 0);

        if (! is_numeric($days) || (int) $days < 1) {
            return static::query()->whereRaw('1 = 0');
        }

        return static::query()->where('updated_at', '<', Date::now()->subDays((int) $days));
    }

    /**
     * The messages go with the conversation, whether or not the database cascades, and its forks lose the link.
     */
    protected function pruning(): void
    {
        // through the base query, so the forks keep their updated_at and their own turn to be pruned
        $this->newQuery()->where('forked_from_id', $this->key())->toBase()->update(['forked_from_id' => null]);
        $this->messages()->delete();
    }

    /**
     * Runs a turn under the conversation's lock, then stores what it changed: a streamed one when its stream ends.
     *
     * @template T
     *
     * @param  Closure(MessageThread, Closure(?CreateResponse): void): T  $turn
     * @param  array<array-key, mixed>|string|null  $message  what the turn was given to send
     * @return T
     */
    private function turn(Closure $turn, array|string|null $message, bool $streamed = false, bool $keepsProgress = false): mixed
    {
        $resumed = $message === null || $message === [];
        $lock = $this->lock();
        $lock->block(self::seconds('wait_seconds', 10));
        $release = true;

        try {
            // the turn as stored now, which another turn may have moved on since this model was read; a conversation
            // deleted since throws before its request is made
            $turnAt = $this->storedRow()->firstOrFail(['turn'])->turn;
            $thread = $this->thread();
            $store = function (?CreateResponse $reply) use ($thread, $turnAt, $lock, $resumed): void {
                try {
                    if ($reply?->stop_reason === 'refusal') {
                        $this->takeBackUnfinished($thread, $resumed);
                    }

                    $this->store($thread, $turnAt);
                } finally {
                    $lock->release();
                }
            };

            try {
                $result = $turn($thread, $store);
            } catch (Throwable $e) {
                // the turns a failed tool run finished were billed, and their tools ran: keep them, once it has any; a run
                // that failed before its first reply stores nothing, as a failed send() doesn't
                if ($keepsProgress) {
                    rescue(function () use ($thread, $turnAt): void {
                        if ($this->isNew($thread->lastMessage())) {
                            $this->store(self::answered($thread), $turnAt);
                        }
                    });
                }

                throw $e;
            }

            if ($streamed) {
                $release = false;
            } else {
                if ($result instanceof CreateResponse && $result->stop_reason === 'refusal') {
                    $this->takeBackUnfinished($thread, $resumed);
                }

                $this->store($thread, $turnAt);
            }

            return $result;
        } finally {
            if ($release) {
                $lock->release();
            }
        }
    }

    /**
     * After a refusal, takes what it answered off the thread, or every later turn would send it again: what waited to be
     * sent (the results a failed run left, a message whose stream was cut off), and with it the exchange that isn't
     * finished, whole, back to the last reply that ended one. Left in part, it can end in what the API takes no user
     * message after: a system message, or a server tool's call without its result. The history the conversation started
     * with stays.
     *
     * @param  bool  $resumed  whether the turn brought no message of its own, so a paused or cut-off turn was sent again
     */
    private function takeBackUnfinished(MessageThread $thread, bool $resumed): void
    {
        $state = $thread->toArray();
        $messages = $state['messages'];
        $stopped = fn (int $at): mixed => is_array($messages[$at]['response'] ?? null) ? $messages[$at]['response']['stop_reason'] ?? null : null;
        // a fork's rows are all its first ones, an unfinished exchange of its source's among them
        $started = $this->storedRow()->value('forked_at') === null ? $this->messages()->toBase()->useWritePdo()->where('turn', 0)->count() : 0;
        $keep = max($started, count($messages) - $state['staged']);

        if ($keep > $started) {
            $last = $messages[$keep - 1];
            $finished = is_array($last['response'] ?? null) && ($last['partial'] ?? false) !== true && ! in_array($stopped($keep - 1), self::UNFINISHED, true);

            if ($stopped($keep - 1) === 'tool_use' || ($resumed && ! $finished)) {
                $keep--;

                while ($keep > $started && (($messages[$keep - 1]['role'] ?? null) !== 'assistant' || in_array($stopped($keep - 1), self::UNFINISHED, true))) {
                    $keep--;
                }
            }
        }

        if ($keep < count($messages)) {
            $thread->rewindTo($thread->fork($keep));
        }
    }

    /**
     * Whether a run got this reply, rather than an earlier turn: a run that tries a cut reply's turn again takes that
     * reply off the thread first, and its row has to stay when the run fails.
     */
    private function isNew(?CreateResponse $reply): bool
    {
        return $reply instanceof CreateResponse && $this->messages()->toBase()->useWritePdo()->where('response_id', $reply->id)->doesntExist();
    }

    /**
     * Writes the thread's state and the messages it added, or its whole history when it no longer starts with the
     * stored one (after a compaction), in one transaction that first moves `turn` on from the turn it loaded.
     */
    private function store(MessageThread $thread, int $turnAt): void
    {
        $state = $thread->toArray();

        $this->getConnection()->transaction(function () use ($state, $turnAt): void {
            $moved = $this->storedRow()->where('turn', $turnAt)->update([
                'state' => self::stateText($state),
                'turn' => $turnAt + 1,
                'updated_at' => Date::now(),
            ]);

            if ($moved === 0) {
                throw ConversationChanged::during($this->key());
            }

            // the rows the thread's history still starts with stay; the rest go (a partial reply sent again, a compaction)
            $rows = $this->storedEntries();
            $entries = array_map(self::entryOf(...), $state['messages']);
            $kept = 0;

            while ($kept < count($rows) && $kept < count($entries) && $rows[$kept] === $entries[$kept]) {
                $kept++;
            }

            // only when there are any: on MySQL, a delete that finds no row locks the gap where other conversations'
            // turns insert theirs, and two of them would deadlock
            if ($kept < count($rows)) {
                $this->messages()->where('position', '>=', $kept)->delete();
            }

            $this->insertMessages(array_slice($state['messages'], $kept), $kept, $turnAt + 1);
        }, attempts: 3);

        $this->forceFill(['state' => self::stateText($state), 'turn' => $turnAt + 1, 'updated_at' => Date::now()]);
        // these alone: what the app set on the model and hasn't saved is still to save
        $this->syncOriginalAttributes(['state', 'turn', 'updated_at']);
        $this->unsetRelation('messages');
    }

    /**
     * The thread without a last reply whose tool calls weren't answered, a history the API would refuse.
     */
    private static function answered(MessageThread $thread): MessageThread
    {
        $messages = $thread->messages();
        $last = $messages[count($messages) - 1] ?? [];
        $blocks = is_array($last['content'] ?? null) ? $last['content'] : [];
        $calls = array_filter($blocks, fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'tool_use');

        if (($last['role'] ?? null) !== 'assistant' || $calls === []) {
            return $thread;
        }

        return $thread->fork(count($messages) - 1);
    }

    /**
     * @param  list<array<array-key, mixed>>  $messages
     */
    private function insertMessages(array $messages, int $from, int $turn = 0): void
    {
        if ($messages === []) {
            return;
        }

        $now = Date::now();
        $rows = [];
        // on the conversation's connection, which `messages()` reads
        $query = $this->messages()->getRelated()->newQuery();

        foreach ($messages as $offset => $message) {
            $response = is_array($message['response'] ?? null) ? $message['response'] : null;
            $rows[] = [
                'conversation_id' => $this->getKey(),
                'position' => $from + $offset,
                ...self::columns($message),
                'response_id' => is_string($response['id'] ?? null) ? $response['id'] : null,
                'model' => is_string($response['model'] ?? null) ? $response['model'] : null,
                'stop_reason' => is_string($response['stop_reason'] ?? null) ? $response['stop_reason'] : null,
                'turn' => $turn,
                'created_at' => $now,
            ];
        }

        // in chunks, under SQL Server's 2,100 bound parameters
        foreach (array_chunk($rows, 100) as $chunk) {
            $query->insert($chunk);
        }
    }

    private function lock(): Lock
    {
        $store = config('anthropic.conversations.lock_store');
        $cache = Cache::store(is_string($store) && $store !== '' ? $store : null)->getStore();

        if (! $cache instanceof LockProvider) {
            throw new InvalidArgumentException('A conversation turn needs a cache store that can lock (anthropic.conversations.lock_store): redis, memcached, database, dynamodb, file or array.');
        }

        // with the database (null for a connection that leaves it to the server), since another one, such as another
        // tenant's, has a conversation of the same ID
        return $cache->lock('anthropic:conversation:'.md5((string) $this->getConnection()->getDatabaseName()).':'.$this->key(), self::seconds('lock_seconds', 600));
    }

    private function key(): int|string
    {
        $key = $this->getKey();

        return is_int($key) || is_string($key) ? $key : '';
    }

    /**
     * This conversation's row, on the database the model came from, never a read replica's copy, which can lag behind
     * the last turn.
     *
     * @return Builder<static>
     */
    private function storedRow(): Builder
    {
        return $this->newQuery()->whereKey($this->getKey())->useWritePdo();
    }

    private function freshState(): string
    {
        $state = $this->storedRow()->value('state');

        return is_string($state) && $state !== '' ? $state : $this->state;
    }

    /**
     * The stored messages in order, each as the JSON text of its entry in the thread's state.
     *
     * @return array<int, string>
     */
    private function storedEntries(): array
    {
        return $this->messages()->toBase()->useWritePdo()->get(['role', 'content', 'extra', 'response', 'partial'])->map(fn (object $row): string => self::entryText($row))->all();
    }

    private static function seconds(string $key, int $default): int
    {
        $seconds = config("anthropic.conversations.{$key}", $default);

        return is_numeric($seconds) ? max(1, (int) $seconds) : $default;
    }

    private static function resource(?string $connection): Messages
    {
        return app(AnthropicManager::class)->connection($connection)->messages();
    }

    /**
     * @param  array<array-key, mixed>|string|null  $message
     * @return array<array-key, mixed>|null
     */
    private static function message(array|string|null $message): ?array
    {
        return is_string($message) ? ['role' => 'user', 'content' => $message] : $message;
    }

    /**
     * `$message` as a list of messages, as the tool runner takes them.
     *
     * @param  array<array-key, mixed>|string|null  $message
     * @return list<mixed>
     */
    private static function messageList(array|string|null $message): array
    {
        $message = self::message($message);

        return match (true) {
            $message === null => [],
            array_is_list($message) => $message,
            default => [$message],
        };
    }

    /**
     * The thread's state without its messages, as the `state` column holds it.
     *
     * @param  array<string, mixed>  $state
     */
    private static function stateText(array $state): string
    {
        unset($state['messages']);

        return AsClaudeContent::encode($state);
    }

    /**
     * A message of the thread's state as the columns its row keeps.
     *
     * @param  array<array-key, mixed>  $message
     * @return array{role: string, content: string, extra: string|null, response: string|null, partial: bool}
     */
    private static function columns(array $message): array
    {
        $response = $message['response'] ?? null;
        $extra = array_diff_key($message, ['role' => true, 'content' => true, 'response' => true, 'partial' => true]);

        return [
            'role' => is_string($message['role'] ?? null) ? $message['role'] : 'user',
            'content' => AsClaudeContent::encode($message['content'] ?? null),
            'extra' => $extra === [] ? null : AsClaudeContent::encode($extra),
            'response' => is_array($response) ? AsClaudeContent::encode($response) : null,
            'partial' => ($message['partial'] ?? false) === true,
        ];
    }

    /**
     * A message of the thread's state as JSON text, as a row assembles it.
     *
     * @param  array<array-key, mixed>  $message
     */
    private static function entryOf(array $message): string
    {
        $columns = self::columns($message);

        return self::entry($columns['role'], $columns['content'], $columns['extra'], $columns['response'], $columns['partial']);
    }

    private static function entryText(object $row): string
    {
        $role = property_exists($row, 'role') && is_string($row->role) ? $row->role : 'user';
        $content = property_exists($row, 'content') && is_string($row->content) ? $row->content : 'null';
        $extra = property_exists($row, 'extra') && is_string($row->extra) ? $row->extra : null;
        $response = property_exists($row, 'response') && is_string($row->response) ? $row->response : null;

        return self::entry($role, $content, $extra, $response, property_exists($row, 'partial') && in_array($row->partial, [true, 1, '1'], true));
    }

    private static function entry(string $role, string $content, ?string $extra, ?string $response, bool $partial): string
    {
        return '{"role":'.AsClaudeContent::encode($role)
            // a system message can hold no content, only its `output_config`
            .($content === 'null' ? '' : ',"content":'.$content)
            .($extra === null ? '' : ','.substr($extra, 1, -1))
            .($response === null ? '' : ',"response":'.$response)
            .($partial ? ',"partial":true' : '').'}';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['turn' => 'integer', 'forked_at' => 'integer'];
    }
}
