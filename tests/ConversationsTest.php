<?php

declare(strict_types=1);

use Anthropic\Exceptions\OverloadedException;
use Anthropic\Laravel\Conversations\Conversation;
use Anthropic\Laravel\Conversations\ConversationMessage;
use Anthropic\Laravel\Conversations\HasClaudeConversations;
use Anthropic\Laravel\Exceptions\ConversationChanged;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\ServiceProvider;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

// The turns are the official SDK's thread example; the replies use the docs' block examples (`Blocks`) in the default
// fake's envelope with the streaming page's container, and the MCP listing is the connector page's, with a composed empty
// `properties`.

class ConversationUser extends Model
{
    use HasClaudeConversations;

    protected $table = 'users';
}

function conversationUser(int $id = 7): ConversationUser
{
    $user = new ConversationUser;
    $user->id = $id;

    return $user;
}

/**
 * A reply holding every kind of block a stored conversation has to replay as it came.
 */
function conversationReply(): CreateResponse
{
    return CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'container' => ['id' => 'container_xyz789', 'expires_at' => '2026-01-20T14:30:00Z'], 'content' => [
        // composed: the thinking text
        Blocks::thinking('The user wants the time; the tool takes no input.'),
        Blocks::serverToolUse(),
        Blocks::webSearchToolResult(),
        ['type' => 'mcp_tool_listing', 'mcp_server_name' => 'example-mcp', 'tools' => [['name' => 'ping', 'description' => 'Returns pong.', 'input_schema' => ['type' => 'object', 'properties' => []]]]],
        ['type' => 'compaction', 'content' => 'The user asked about the weather in Paris and a sum.'],
        Blocks::toolUse('get_time'),
    ]]);
}

function conversationAnswer(string $id = 'msg_011CgZT9zeQfqX2AGTJXoTEF', string $text = 'Hello!'): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [Blocks::text($text)]]);
}

/**
 * @return array<string, mixed>
 */
function conversationParameters(): array
{
    return ['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'system' => 'Answer in one short sentence.'];
}

/**
 * @return list<array<string, mixed>>
 */
function conversationRequests(): array
{
    return array_map(fn ($request): array => $request->args()[0], Anthropic::sent(Messages::class));
}

function conversationTimeResult(): array
{
    return ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '12:00']]];
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test']);
    Anthropic::fake();
    (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
});

test('a stored conversation replays every Claude-only block as it came, rebuilt from its rows', function () {
    Anthropic::fake([conversationReply(), conversationAnswer()]);

    $conversation = conversationUser()->startClaudeConversation(conversationParameters());
    $conversation->send('Hello');
    Conversation::query()->findOrFail($conversation->id)->send(conversationTimeResult());
    [, $second] = conversationRequests();
    $rows = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('position')->get();

    expect($second)->not->toHaveKey('thread')
        ->and($second['system'])->toBe('Answer in one short sentence.')
        ->and($second['container'])->toBe('container_xyz789')
        ->and(json_encode($second['messages'][1]))->toBe(json_encode(['role' => 'assistant', 'content' => conversationReply()->toArray()['content']]))
        ->and(json_encode($second['messages'][1]['content'][3]['tools'][0]['input_schema']))->toBe('{"type":"object","properties":{}}')
        ->and(json_encode($second['messages'][1]['content'][5]['input']))->toBe('{}')
        ->and($rows->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant'])
        ->and($rows[1]->getRawOriginal('content'))->toContain('"signature":"EqQBCgIYAhIM1gbcDa9GJwZA2b3hGgxBdjrkzLoky3dl1pkiMOYds"')->toContain('"input":{}')
        ->and($rows[1]->response_id)->toBe('msg_011CgZT9wyRuVTS1vFiVBniU')
        ->and($rows[1]->stop_reason)->toBe('tool_use')
        ->and($rows[3]->content)->toBe([['type' => 'text', 'text' => 'Hello!']])
        ->and($conversation->fresh()?->turn)->toBe(2)
        ->and($conversation->owner_id)->toBe(7);
});

test('in thread mode a turn continues the thread with only its new messages, rebuilt from the rows', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer()]);

    $conversation = Conversation::start(conversationParameters(), mode: Conversation::THREAD);
    $conversation->send('Hello');
    Conversation::query()->findOrFail($conversation->id)->send('And again');
    [$first, $second] = conversationRequests();

    expect($first['thread'])->toBe(['type' => 'create'])
        ->and($second['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and($second['messages'])->toBe([['role' => 'user', 'content' => 'And again']])
        ->and($conversation->history())->toHaveCount(4);
});

test('a streamed turn is stored when its stream ends, the conversation locked until then', function () {
    Anthropic::fake([CreateStreamedResponse::fake(conversationAnswer()), CreateStreamedResponse::fake(conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL'))]);
    $conversation = Conversation::start(conversationParameters());

    $stream = $conversation->stream('Hello');
    $locked = ! Cache::lock('anthropic:conversation:'.$conversation->id, 1)->get();
    $text = $stream->finalText();
    $released = Cache::lock('anthropic:conversation:'.$conversation->id, 1)->get();
    Cache::lock('anthropic:conversation:'.$conversation->id)->forceRelease();

    // a stream dropped unread lets the conversation go, its message taken back, as a thread takes it
    $dropped = $conversation->stream('And again');
    unset($dropped);

    expect($locked)->toBeTrue()
        ->and($text)->toBe('Hello!')
        ->and($released)->toBeTrue()
        ->and(Cache::lock('anthropic:conversation:'.$conversation->id, 1)->get())->toBeTrue()
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant']);
});

test('a turn whose stream ended early is sent again, and the stored history follows the thread', function () {
    // composed: the streaming page's opening events, cut off before the reply ends
    $cut = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hel']],
    ]);
    Anthropic::fake([$cut, conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $conversation = Conversation::start(conversationParameters());

    $conversation->stream('Hello')->finalText();
    $partial = $conversation->messages()->get(['role', 'partial'])->toArray();
    $conversation->send();

    expect($partial)->toBe([['role' => 'user', 'partial' => false], ['role' => 'assistant', 'partial' => true]])
        ->and(conversationRequests()[1]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']])
        // the user's row stays as the first turn wrote it; only the reply is new
        ->and($conversation->messages()->get(['position', 'role', 'response_id', 'partial', 'turn'])->toArray())->toBe([
            ['position' => 0, 'role' => 'user', 'response_id' => null, 'partial' => false, 'turn' => 1],
            ['position' => 1, 'role' => 'assistant', 'response_id' => 'msg_01XFDUDYJgAACzvnptvVoYEL', 'partial' => false, 'turn' => 2],
        ]);
});

test('a turn waits for another one\'s lock, and one that ran past an expired lock stores nothing', function () {
    config(['anthropic.conversations.wait_seconds' => 1]);
    $conversation = Conversation::start(conversationParameters());
    $held = Cache::lock('anthropic:conversation:'.$conversation->id, 10);
    $held->get();

    expect(fn () => $conversation->send('Hello'))->toThrow(LockTimeoutException::class);

    $held->release();
    // another turn writes while this one's request is out
    Anthropic::fake()->respondTo([Messages::class, 'create'], function () use ($conversation): CreateResponse {
        Conversation::query()->whereKey($conversation->id)->update(['turn' => 5]);

        return conversationAnswer();
    });

    expect(fn () => $conversation->send('Hello'))->toThrow(ConversationChanged::class, "The conversation [{$conversation->id}] took another turn while this one ran")
        ->and(Anthropic::sent(Messages::class))->toHaveCount(1)
        ->and($conversation->messages()->count())->toBe(0)
        ->and(Cache::lock('anthropic:conversation:'.$conversation->id, 1)->get())->toBeTrue();
});

test('a fork at a message starts its own conversation with the history up to it', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer(), conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $conversation = conversationUser()->startClaudeConversation(conversationParameters(), Conversation::THREAD);
    $conversation->send('Hello');
    $conversation->send('And again');

    $fork = $conversation->fork(at: 2);
    $fork->send('Something else');
    $sent = conversationRequests()[2];

    expect($fork->id)->not->toBe($conversation->id)
        ->and($fork->forked_from_id)->toBe($conversation->id)
        ->and($fork->forked_at)->toBe(2)
        ->and($fork->owner_id)->toBe(7)
        ->and($sent['thread'])->toBe(['type' => 'create'])
        ->and(array_column($sent['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($conversation->messages()->count())->toBe(4)
        ->and($fork->messages()->count())->toBe(4);
});

test('runTools() stores every turn of the tool runner', function () {
    Anthropic::fake([CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time')]]), conversationAnswer('msg_011CgZT9zeQfqX2AGTJXoTEF', 'It is 12:00.')]);
    $conversation = Conversation::start(conversationParameters());

    $final = $conversation->runTools([Anthropic::tool(fn (): string => '12:00', name: 'get_time')], 'What time is it?');

    expect($final->content[0]->text)->toBe('It is 12:00.')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant'])
        ->and($conversation->messages()->get()[2]->content)->toBe([['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '12:00']])
        ->and($conversation->turn)->toBe(1);
});

test('a tool run that fails partway keeps the turns it finished, and the run\'s own fields go with it', function () {
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    Anthropic::fake([
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time', [], 'toolu_01A09q90qw90lq917835lq9')]]),
        CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time')]]),
        OverloadedException::fake(),
        conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL', 'It is 12:00.'),
        conversationAnswer('msg_01Aq9w938a90dw8q'),
    ]);
    $conversation = Conversation::start(conversationParameters());

    expect(fn () => $conversation->runTools($tools, 'What time is it?', ['temperature' => 0.5]))->toThrow(OverloadedException::class);
    // the second reply's results were staged before its request failed, so the next run sends them
    $kept = $conversation->messages()->pluck('role')->all();

    $conversation->runTools($tools);
    $conversation->send('Thanks');
    $requests = conversationRequests();

    expect($kept)->toBe(['user', 'assistant', 'user', 'assistant', 'user'])
        ->and($requests[0]['temperature'])->toBe(0.5)
        ->and(array_column($requests[3]['messages'], 'role'))->toBe(['user', 'assistant', 'user', 'assistant', 'user'])
        ->and($requests[4])->not->toHaveKey('temperature')
        ->and($requests[4]['tools'][0]['name'])->toBe('get_time')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant', 'user', 'assistant', 'user', 'assistant']);
});

test('a fork leaves the source\'s loaded messages behind, a threaded run refuses a system of its own, and pruning a source keeps its forks', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU')]);
    $conversation = Conversation::start(conversationParameters(), mode: Conversation::THREAD);
    $conversation->send('Hello');
    $conversation->load('messages');

    $fork = $conversation->fork(at: 1);
    $fork->update(['updated_at' => now()->subDay()]);
    $touched = $fork->fresh()?->updated_at?->toDateTimeString();
    Conversation::query()->whereKey($conversation->id)->update(['updated_at' => now()->subDays(40)]);
    config(['anthropic.conversations.prune_after_days' => 30]);
    $this->artisan('model:prune', ['--model' => Conversation::class])->assertSuccessful();

    expect($fork->messages)->toHaveCount(1)
        ->and(fn () => $fork->runTools([], 'Hi', ['system' => 'Answer at length.']))->toThrow(InvalidArgumentException::class, 'A threaded conversation keeps the system it started with')
        ->and(Conversation::query()->whereKey($conversation->id)->exists())->toBeFalse()
        ->and($fork->fresh()?->forked_from_id)->toBeNull()
        ->and($fork->fresh()?->updated_at?->toDateTimeString())->toBe($touched);
});

test('a tool run that fails before its first reply stores nothing', function () {
    Anthropic::fake([OverloadedException::fake()]);
    $conversation = Conversation::start(conversationParameters());

    expect(fn () => $conversation->runTools([Anthropic::tool(fn (): string => '12:00', name: 'get_time')], 'What time is it?'))->toThrow(OverloadedException::class)
        ->and($conversation->messages()->count())->toBe(0)
        ->and($conversation->fresh()?->turn)->toBe(0);
});

test('a stream that ends after another turn stored throws to its reader, and lets the conversation go', function () {
    $conversation = Conversation::start(conversationParameters());
    Anthropic::fake()->respondTo([Messages::class, 'createStreamed'], function () use ($conversation) {
        Conversation::query()->whereKey($conversation->id)->update(['turn' => 5]);

        return CreateStreamedResponse::fake(conversationAnswer());
    });

    expect(fn () => $conversation->stream('Hello')->finalText())->toThrow(ConversationChanged::class)
        ->and($conversation->messages()->count())->toBe(0)
        ->and(Cache::lock('anthropic:conversation:'.$conversation->id, 1)->get())->toBeTrue();
});

test('nothing touches the database until a conversation is used', function () {
    Schema::dropIfExists('anthropic_conversation_messages');
    Schema::dropIfExists('anthropic_conversations');
    Anthropic::fake([conversationAnswer()]);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    Anthropic::messages()->create(conversationParameters());
    Anthropic::messages()->thread(conversationParameters());

    expect($queries)->toBe(0);
});

test('conversations untouched for prune_after_days are pruned with their messages, none by default', function () {
    Anthropic::fake([conversationAnswer()]);
    $old = Conversation::start(conversationParameters());
    $old->send('Hello');
    Conversation::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(40)]);
    $recent = Conversation::start(conversationParameters());

    $this->artisan('model:prune', ['--model' => Conversation::class])->assertSuccessful();
    $kept = Conversation::query()->count();

    config(['anthropic.conversations.prune_after_days' => 30]);
    $this->artisan('model:prune', ['--model' => Conversation::class])->assertSuccessful();

    expect($kept)->toBe(2)
        ->and(Conversation::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(ConversationMessage::query()->where('conversation_id', $old->id)->count())->toBe(0);
});

test('the migration is published under its own tag, and a cache store that cannot lock is refused', function () {
    Cache::extend('plain', fn () => Cache::repository(new class implements Store
    {
        public function get($key): mixed
        {
            return null;
        }

        public function many(array $keys): array
        {
            return [];
        }

        public function put($key, $value, $seconds): bool
        {
            return true;
        }

        public function putMany(array $values, $seconds): bool
        {
            return true;
        }

        public function increment($key, $value = 1): int|bool
        {
            return false;
        }

        public function decrement($key, $value = 1): int|bool
        {
            return false;
        }

        public function forever($key, $value): bool
        {
            return true;
        }

        public function forget($key): bool
        {
            return true;
        }

        public function flush(): bool
        {
            return true;
        }

        public function getPrefix(): string
        {
            return '';
        }

        // Laravel 13's contract has it, 12's doesn't
        public function touch($key, $seconds): bool
        {
            return true;
        }
    }));
    config(['anthropic.conversations.lock_store' => 'plain', 'cache.stores.plain' => ['driver' => 'plain']]);
    $conversation = Conversation::start(conversationParameters());

    expect(BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-conversation-migrations'))->toHaveCount(1)
        ->and(array_keys(BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-migrations'))[0])->not->toContain('conversations')
        ->and(fn () => $conversation->send('Hello'))->toThrow(InvalidArgumentException::class, 'A conversation turn needs a cache store that can lock')
        ->and(fn () => Conversation::start(conversationParameters(), mode: 'stateless'))->toThrow(InvalidArgumentException::class, "A conversation's mode is replay or thread, [stateless] given.");
});
