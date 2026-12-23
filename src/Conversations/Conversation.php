<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Conversations;

use Anthropic\Exceptions\ToolError;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Casts\AsClaudeContent;
use Anthropic\Laravel\Exceptions\ConversationChanged;
use Anthropic\Laravel\Resources\Messages;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Laravel\Threads\MessageThread;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\StreamResponse as ClientStreamResponse;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Threads\MessageThread as ClientMessageThread;
use Anthropic\Threads\RunningCalls;
use Anthropic\Threads\ToolOutput;
use Anthropic\Tools\BaseToolRunner;
use Anthropic\Tools\WaitTool;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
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
 * A tool that runs on in a queued job (`ToolRunning`, with a `WaitTool` among the tools) gives its result with `finish()`,
 * from any process and without that lock: it waits in `anthropic_conversation_results` until a turn takes it.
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
     * The conversations whose tools this process is running, by their lock's name: a job on the `sync` queue runs inside one.
     *
     * @var array<string, true>
     */
    private static array $running = [];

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
     * it with its reply. Without a message, a turn that stopped early goes on where it stopped, for 24 hours when its reply
     * holds a resumption token; one cut with none starts again, its new reply in the old one's place. A message Claude refuses isn't kept, and neither is what the turn sent beside it, or
     * without one: the tool results a failed run left, a paused turn, a message sent again after its stream was cut off.
     *
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters  fields of `create()` for this turn only
     */
    public function send(array|string|null $message = null, array $parameters = []): CreateResponse
    {
        return $this->turn(function (MessageThread $thread) use ($message, $parameters): CreateResponse {
            $reply = $thread->send(self::message($message), $parameters);
            $this->takeBackRefused($thread, $reply, $message);

            return $reply;
        });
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
        return $this->turn(fn (MessageThread $thread, Closure $store): StreamResponse => $thread->sendStream(self::message($message), $parameters)->onEnd(fn (ClientStreamResponse $stream) => $store($stream->currentMessage(), $message)), streamed: true);
    }

    /**
     * Runs the tool runner over the conversation until a reply makes no call, and stores every turn: `$message` first,
     * when given. A run that fails partway keeps the turns it finished, without a reply whose calls went unanswered;
     * run it again without a message to go on. A reply that never matched its schema (`schema_enforcement_failed`) isn't
     * kept: run again without a message when the run got another reply before it, else with its message again, which was
     * taken back. A run Claude refuses is taken back whole, as `send()` takes a refused message back. The tools' definitions
     * stay with the conversation, their handlers don't. A tool that runs on leaves the run to end while Claude waits for it:
     * its job calls `finish()`, and `continueRun()` goes on.
     *
     * @param  list<class-string|object|array<array-key, mixed>>  $tools
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters  fields of `create()` for this run only
     */
    public function runTools(array $tools, array|string|null $message = null, array $parameters = [], ?int $maxIterations = null): CreateResponse
    {
        return $this->turn(fn (MessageThread $thread, Closure $store, Closure $receive): CreateResponse => $this->run($thread, $receive, $tools, $message, $parameters, $maxIterations), keepsProgress: true);
    }

    /**
     * Goes on with what `finish()` or `progress()` brought of the calls that run on, as `runTools()` with no message does: for
     * the job that ended one, or a job of its own. Null, with no request sent, when there's nothing to go on with: another turn
     * took the result, the conversation is paused (`runTools()` or a message goes on there), or a call that nobody answered is
     * in the way. Null too inside a run of this conversation, as on the `sync` queue, since that run takes the result itself.
     *
     * @param  list<class-string|object|array<array-key, mixed>>  $tools
     * @param  array<string, mixed>  $parameters  fields of `create()` for this run only
     */
    public function continueRun(array $tools, array $parameters = [], ?int $maxIterations = null): ?CreateResponse
    {
        if (isset(self::$running[$this->lockName()])) {
            return null;
        }

        return $this->turn(function (MessageThread $thread, Closure $store, Closure $receive) use ($tools, $parameters, $maxIterations): ?CreateResponse {
            // the results a failed run left wait for a request too; a paused thread has neither
            $waits = $thread->hasResults() || $thread->toArray()['staged'] > 0;

            return $waits && ! $thread->leavesCalls() ? $this->run($thread, $receive, $tools, null, $parameters, $maxIterations) : null;
        }, keepsProgress: true);
    }

    /**
     * Ends a call that runs on with its outcome: what a tool returns, or a `ToolError` for one that failed. Any process can call
     * it, a queued job among them, while a turn is under way too: the next turn takes it, or a run once Claude has replied. One
     * for a call that has ended, or that the conversation doesn't know, is dropped then, so a job may run twice.
     */
    public function finish(string $toolUseId, mixed $result = null): void
    {
        $this->report($toolUseId, $result, ends: true);
    }

    /**
     * Tells Claude how far a call that runs on has come, with the next request that is sent: what the updates before didn't say.
     */
    public function progress(string $toolUseId, mixed $output): void
    {
        $this->report($toolUseId, $output, ends: false);
    }

    /**
     * The tool calls that run on, as their `tool_use` blocks, without those whose outcome has come. It reads the conversation as
     * stored, so a call that a run still under way started is there once that run has ended.
     *
     * @return list<array<array-key, mixed>>
     */
    public function runningCalls(): array
    {
        return $this->threadWithResults()->runningCalls();
    }

    /**
     * @param  Closure(MessageThread): void  $receive
     * @param  list<class-string|object|array<array-key, mixed>>  $tools
     * @param  array<array-key, mixed>|string|null  $message
     * @param  array<string, mixed>  $parameters
     */
    private function run(MessageThread $thread, Closure $receive, array $tools, array|string|null $message, array $parameters, ?int $maxIterations): CreateResponse
    {
        $lock = $this->lockName();
        self::$running[$lock] = true;

        try {
            // a thread keeps the system it was created with, so a run can't change it for itself alone
            if ($thread->isThreading() && array_key_exists('system', $parameters)) {
                throw new InvalidArgumentException('A threaded conversation keeps the system it started with: give it when the conversation starts.');
            }

            // the runner keeps its fields on the thread, so the run's own go back to what they were after it; the container
            // its replies ran in stays, as a reply's does
            $before = $thread->parameters();
            $own = array_diff_key($parameters, ['messages' => true, 'container' => true]);
            $unrun = $thread->fork();
            $reply = null;
            $replies = [];
            $tools = array_map(fn (string|object|array $tool): string|object|array => self::receiving($tool, fn () => $receive($thread)), $tools);

            try {
                foreach (self::resource($this->anthropic_connection)->toolRunner([...$parameters, 'messages' => self::messageList($message)], $tools, $maxIterations, thread: $thread) as $replied) {
                    $replies[] = $replied;
                    // what a job has brought meanwhile goes with the next request, or carries the run on
                    $receive($thread);
                }

                // a run given nothing, while a call still runs and nothing has come, sends no request: the last reply stands
                $reply = array_pop($replies) ?? (self::messageList($message) === [] && $thread->runningCalls() !== [] ? $thread->lastMessage() : null) ?? throw new RuntimeException('The tool runner ended without a reply.');
            } finally {
                // a refused run took its fields off the thread with it, and a paused turn it went back to has its own
                if ($reply?->stop_reason !== 'refusal' || ! $thread->isPaused()) {
                    $thread->update([...array_fill_keys(array_keys($own), null), ...array_intersect_key($before, $own)]);
                    // a paused turn goes on with the fields it had, or the API refuses it
                    $thread->keepParameters($own);
                }
            }

            // a run Claude refused is off the thread, or every later turn that sends it is refused too. Output that never
            // matched its schema costs the run its last reply alone: the calls it had answered ran, so its turns stay, their
            // results waiting for a run without a message; a run that had none takes its message back
            if ($reply->stop_reason === 'schema_enforcement_failed' && ! $this->isNew($thread->lastMessage())) {
                $thread->rewindTo($unrun);
            }

            // what waited before the run was refused only when its first turn was, however often that was resumed
            if (array_filter($replies, fn (CreateResponse $one): bool => $one->resumptionToken() === null) === []) {
                $this->takeBackRefused($thread, $reply, $message);
            }

            return $reply;
        } finally {
            unset(self::$running[$lock]);
        }
    }

    /**
     * A wait tool whose `until` holds the run takes what came meanwhile once it's done, its definition its own; any other tool
     * stays as it is.
     *
     * @param  class-string|object|array<array-key, mixed>  $tool
     * @param  Closure(): void  $receive
     * @return class-string|object|array<array-key, mixed>
     */
    private static function receiving(string|object|array $tool, Closure $receive): string|object|array
    {
        // the container can give the class an `until`
        $wait = is_string($tool) && is_a($tool, WaitTool::class, true) ? app($tool) : $tool;

        if (! $wait instanceof WaitTool || ! $wait->until instanceof Closure) {
            return $tool;
        }

        return new class($wait, $wait->until, $receive) extends WaitTool
        {
            public function __construct(private readonly WaitTool $tool, Closure $until, Closure $receive)
            {
                parent::__construct($tool->maxSeconds, function (BaseToolRunner $runner, ?int $seconds) use ($until, $receive): void {
                    $until($runner, $seconds);
                    $receive();
                }, $tool->options);
            }

            public function toArray(): array
            {
                return $this->tool->toArray();
            }
        };
    }

    /**
     * A new conversation with this one's fields and history, its first `$at` messages when given, which starts a new
     * thread on its first turn.
     */
    public function fork(?int $at = null): static
    {
        // from the row as stored: this model can hold counts a query added, or only some of its columns
        $stored = $this->newModelQuery()->whereKey($this->getKey())->useWritePdo()->firstOrFail();
        $state = $stored->threadWithResults()->fork($at)->toArray();
        // each message keeps the turn that stored it, 0 for the history the first conversation started with
        $turns = $stored->messages()->toBase()->useWritePdo()->pluck('turn')->map(fn (mixed $turn): int => is_numeric($turn) ? (int) $turn : 0)->all();
        $conversation = $stored->replicate(['state'])->setConnection($this->getConnectionName());
        $conversation->setRelations(array_intersect_key($this->getRelations(), ['owner' => true]));
        $conversation->forceFill(['state' => self::stateText($state), 'forked_from_id' => $this->getKey(), 'forked_at' => count($state['messages'])]);

        $conversation->getConnection()->transaction(function () use ($conversation, $state, $turns): void {
            $conversation->save();
            $conversation->insertMessages($state['messages'], 0, $turns);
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
     * The messages and what waits for its calls go with the conversation, whether or not the database cascades, and its forks
     * lose the link.
     */
    protected function pruning(): void
    {
        // through the base query, so the forks keep their updated_at and their own turn to be pruned
        $this->newQuery()->where('forked_from_id', $this->key())->toBase()->update(['forked_from_id' => null]);
        $this->messages()->delete();

        if ($this->hasResultsTable()) {
            $this->results()->delete();
        }
    }

    /**
     * Runs a turn under the conversation's lock, then stores what it changed: a streamed one when its stream ends.
     *
     * @template T
     *
     * @param  Closure(MessageThread, Closure(?CreateResponse, array<array-key, mixed>|string|null): void, Closure(MessageThread): void): T  $turn
     * @return T null from a turn that sent nothing, stored only when it took a result
     */
    private function turn(Closure $turn, bool $streamed = false, bool $keepsProgress = false): mixed
    {
        $lock = $this->lock();
        $lock->block(self::seconds('wait_seconds', 10));
        $release = true;

        try {
            // the turn as stored now, which another turn may have moved on since this model was read; a conversation
            // deleted since throws before its request is made
            $turnAt = $this->storedRow()->firstOrFail(['turn'])->turn;
            $thread = $this->thread();
            $received = [];
            $receive = function (ClientMessageThread $thread) use (&$received): void {
                $received = [...$received, ...$this->receive($thread, $received)];
            };
            $receive($thread);
            $store = function (?CreateResponse $reply, array|string|null $message) use ($thread, $turnAt, $lock, &$received): void {
                try {
                    $this->takeBackRefused($thread, $reply, $message);
                    $this->store($thread, $turnAt, $received);
                } finally {
                    $lock->release();
                }
            };

            try {
                $result = $turn($thread, $store, $receive);
            } catch (Throwable $e) {
                // the turns a failed tool run finished were billed, and their tools ran: keep them, once it has any; a run
                // that failed before its first reply stores nothing, as a failed send() doesn't
                if ($keepsProgress) {
                    rescue(function () use ($thread, $turnAt, $received): void {
                        if ($this->isNew($thread->lastMessage())) {
                            $this->store(self::answered($thread), $turnAt, $received);
                        }
                    });
                }

                throw $e;
            }

            if ($streamed) {
                $release = false;
            } elseif ($result !== null || $received !== []) {
                $this->store($thread, $turnAt, $received);
            }

            return $result;
        } finally {
            if ($release) {
                $lock->release();
            }
        }
    }

    /**
     * After a refusal, takes off the thread what the turn sent without being given it, or every later turn would send it
     * again: a failed run's results, a paused reply, a message sent again after its stream was cut off. The history the
     * conversation started with stays.
     *
     * @param  array<array-key, mixed>|string|null  $message  what the turn was given
     */
    private function takeBackRefused(MessageThread $thread, ?CreateResponse $reply, array|string|null $message): void
    {
        if ($reply?->stop_reason === 'refusal') {
            $thread->takeBackRefused($message === null || $message === [], $this->messages()->toBase()->useWritePdo()->where('turn', 0)->count());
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
     * stored one (after a compaction), in one transaction that first moves `turn` on from the turn it loaded. The results the
     * turn took are in either, so their rows go.
     *
     * @param  list<int>  $received
     */
    private function store(MessageThread $thread, int $turnAt, array $received): void
    {
        $state = $thread->toArray();

        $this->getConnection()->transaction(function () use ($state, $turnAt, $received): void {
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

            foreach (array_chunk($received, 1000) as $ids) {
                $this->results()->whereIn('id', $ids)->delete();
            }
        }, attempts: 3);

        $this->forceFill(['state' => self::stateText($state), 'turn' => $turnAt + 1, 'updated_at' => Date::now()]);
        // these alone: what the app set on the model and hasn't saved is still to save
        $this->syncOriginalAttributes(['state', 'turn', 'updated_at']);
        $this->unsetRelation('messages');
    }

    /**
     * The thread without a last reply whose turn's tool calls weren't answered, in it or in a part before it that it went on
     * from: a history the API would refuse. A paused turn stays, since it goes on as it is, and so does one that only waits,
     * which the next turn answers.
     */
    private static function answered(MessageThread $thread): MessageThread
    {
        $messages = $thread->messages();

        if ($thread->isPaused()) {
            return $thread;
        }

        foreach (array_reverse($messages) as $message) {
            if (($message['role'] ?? null) !== 'assistant') {
                break;
            }

            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && (! RunningCalls::isWait($block) || $thread->leavesCalls())) {
                    return $thread->fork(count($messages) - 1);
                }
            }
        }

        return $thread;
    }

    /**
     * @param  list<array<array-key, mixed>>  $messages
     * @param  int|array<array-key, int>  $turn  the turn that stores them, or each one's own
     */
    private function insertMessages(array $messages, int $from, int|array $turn = 0): void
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
                'turn' => is_int($turn) ? $turn : $turn[$offset] ?? 0,
                'created_at' => $now,
            ];
        }

        // in chunks, under SQL Server's 2,100 bound parameters
        foreach (array_chunk($rows, 100) as $chunk) {
            $query->insert($chunk);
        }
    }

    /**
     * Keeps what came of a call that runs on, checked here so that a result the API would refuse fails its own job, not every
     * turn after it.
     */
    private function report(string $toolUseId, mixed $output, bool $ends): void
    {
        $result = ToolOutput::later($toolUseId, $output, $ends);

        if ($result !== null) {
            // tried again on a deadlock, which MySQL can answer an insert with while a turn deletes the rows it took
            $this->getConnection()->transaction(fn (): bool => $this->results()->insert(['conversation_id' => $this->getKey(), 'tool_use_id' => $toolUseId, 'result' => AsClaudeContent::encode($result), 'created_at' => Date::now()]), attempts: 3);
        }
    }

    /**
     * Gives the thread what waits for its calls, and returns the rows' IDs.
     *
     * @param  list<int>  $received  the rows it was given already
     * @return list<int>
     */
    private function receive(ClientMessageThread $thread, array $received = []): array
    {
        return $thread->runningCalls() === [] ? [] : self::give($thread, $this->waitingRows($received));
    }

    /**
     * What waits for the conversation's calls, but for the rows given already; none in an app that hasn't published the table,
     * whose own running results, sent by hand, need none.
     *
     * @param  list<int>  $received
     * @return Collection<int, stdClass>
     */
    private function waitingRows(array $received = []): Collection
    {
        // the IDs in the text: SQL Server takes 2,100 bound parameters
        return $this->hasResultsTable()
            ? $this->results()->useWritePdo()->whereIntegerNotInRaw('id', ['received' => $received])->orderBy('id')->get(['id', 'tool_use_id', 'result'])
            : new Collection;
    }

    private function hasResultsTable(): bool
    {
        return $this->getConnection()->getSchemaBuilder()->hasTable('anthropic_conversation_results');
    }

    /**
     * The conversation as a thread that has what waits for its calls.
     */
    private function threadWithResults(): MessageThread
    {
        $thread = $this->thread();

        if ($thread->runningCalls() === []) {
            return $thread;
        }

        // the rows first: a turn that took them in between has them in the thread it stored
        $rows = $this->waitingRows();
        $thread = $this->thread();
        self::give($thread, $rows);

        return $thread;
    }

    /**
     * A row for a call that has ended, or that the thread doesn't know, is taken too, and dropped.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return list<int>
     */
    private static function give(ClientMessageThread $thread, Collection $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            // an empty object in a block stays one
            $result = is_string($row->result) ? EmptyObjects::decode($row->result) : null;
            $content = is_array($result) ? $result['content'] ?? null : null;
            $toolUseId = is_string($row->tool_use_id) ? $row->tool_use_id : '';

            match (is_array($result) ? $result['status'] ?? null : null) {
                'running' => $thread->progress($toolUseId, $content),
                'failed' => $thread->finish($toolUseId, new ToolError(is_string($content) || is_array($content) ? $content : '')),
                default => $thread->finish($toolUseId, $content),
            };

            $ids[] = is_numeric($row->id) ? (int) $row->id : 0;
        }

        return $ids;
    }

    /**
     * The rows of what came of the conversation's calls, on its own database.
     */
    private function results(): QueryBuilder
    {
        return $this->getConnection()->table('anthropic_conversation_results')->where('conversation_id', $this->getKey());
    }

    private function lock(): Lock
    {
        $store = config('anthropic.conversations.lock_store');
        $cache = Cache::store(is_string($store) && $store !== '' ? $store : null)->getStore();

        if (! $cache instanceof LockProvider) {
            throw new InvalidArgumentException('A conversation turn needs a cache store that can lock (anthropic.conversations.lock_store): redis, memcached, database, dynamodb, file or array.');
        }

        return $cache->lock($this->lockName(), self::seconds('lock_seconds', 600));
    }

    /**
     * With the database (null for a connection that leaves it to the server), since another one, such as another tenant's, has
     * a conversation of the same ID.
     */
    private function lockName(): string
    {
        return 'anthropic:conversation:'.md5((string) $this->getConnection()->getDatabaseName()).':'.$this->key();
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
