<?php

declare(strict_types=1);

use Anthropic\Exceptions\BadRequestException;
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
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Testing\Blocks;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

// The turns are the official SDK's thread example; the replies use the docs' block examples (`Blocks`) in the default
// fake's envelope with the streaming page's container, and the MCP listing is the connector page's, with a composed empty
// `properties`.

class TenantConversation extends Conversation
{
    protected $connection = 'tenant';
}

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

function conversationLockName(Conversation $conversation): string
{
    return 'anthropic:conversation:'.md5($conversation->getConnection()->getDatabaseName()).':'.$conversation->id;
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
    $locked = ! Cache::lock(conversationLockName($conversation), 1)->get();
    $text = $stream->finalText();
    $released = Cache::lock(conversationLockName($conversation), 1)->get();
    Cache::lock(conversationLockName($conversation))->forceRelease();

    // a stream dropped unread lets the conversation go, its message taken back, as a thread takes it
    $dropped = $conversation->stream('And again');
    unset($dropped);

    expect($locked)->toBeTrue()
        ->and($text)->toBe('Hello!')
        ->and($released)->toBeTrue()
        ->and(Cache::lock(conversationLockName($conversation), 1)->get())->toBeTrue()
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
    $held = Cache::lock(conversationLockName($conversation), 10);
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
        ->and(Cache::lock(conversationLockName($conversation), 1)->get())->toBeTrue();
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
        ->and(Cache::lock(conversationLockName($conversation), 1)->get())->toBeTrue();
});

test('a run Claude refuses is taken back whole, so the next turn doesn\'t send what was refused', function (string $mode, array $replies) {
    Anthropic::fake([conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL'), ...$replies, conversationAnswer()]);
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    $conversation = Conversation::start([...conversationParameters(), 'tools' => $tools], mode: $mode);
    $conversation->send('Hello');

    $reply = $conversation->runTools($tools, 'Something Claude refuses');
    $kept = $conversation->messages()->pluck('role')->all();
    Conversation::query()->findOrFail($conversation->id)->send('And again');
    $requests = conversationRequests();
    $next = end($requests);

    expect($reply->stop_reason)->toBe('refusal')
        ->and($kept)->toBe(['user', 'assistant'])
        ->and($next['messages'])->toBe([['role' => 'user', 'content' => 'Hello'], ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello!']]], ['role' => 'user', 'content' => 'And again']])
        ->and($next['thread'] ?? null)->toBe($mode === Conversation::THREAD ? ['type' => 'create'] : null);
})->with([Conversation::REPLAY, Conversation::THREAD])->with(function (): array {
    $refusal = CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'refusal', 'content' => []]);

    return [
        'its first reply' => [[$refusal]],
        'a reply after a tool ran' => [[CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time')]]), $refusal]],
    ];
});

test('a conversation the API takes no thread from stays without one after a refused run', function () {
    $unsupported = BadRequestException::fake(['details' => ['error_code' => 'thread_unsupported_request']]);
    Anthropic::fake([$unsupported, CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'refusal', 'content' => []]), conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters(), mode: Conversation::THREAD);
    $conversation->runTools([], 'Something Claude refuses');
    Conversation::query()->findOrFail($conversation->id)->send('Hello');
    $requests = conversationRequests();

    // no third request on a thread, which the API would refuse again
    expect($requests)->toHaveCount(3)
        ->and($requests[2])->not->toHaveKey('thread')
        ->and($requests[2]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']]);
});

test('a run whose reply never matched its schema keeps the turns it finished, and goes on from them without running a tool again', function (string $mode) {
    $ran = 0;
    $tools = [Anthropic::tool(function () use (&$ran): string {
        $ran++;

        return '12:00';
    }, name: 'get_time')];
    $call = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time')]]);
    $failed = CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'schema_enforcement_failed', 'content' => []]);
    Anthropic::fake([$call, $failed, conversationAnswer()]);
    $conversation = Conversation::start([...conversationParameters(), 'tools' => $tools], mode: $mode);

    $reply = $conversation->runTools($tools, 'What time is it?');
    $kept = $conversation->messages()->pluck('role')->all();
    $final = Conversation::query()->findOrFail($conversation->id)->runTools($tools);
    $requests = conversationRequests();

    expect($reply->stop_reason)->toBe('schema_enforcement_failed')
        ->and($kept)->toBe(['user', 'assistant', 'user'])
        ->and($final->stop_reason)->toBe('end_turn')
        ->and($ran)->toBe(1)
        // the same messages as the request that failed, the tool's result last
        ->and(array_column($requests[2]['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($requests[2]['messages'][2]['content'][0]['content'])->toBe('12:00')
        ->and($requests[2]['thread'] ?? null)->toBe($mode === Conversation::THREAD ? ['type' => 'create'] : null)
        ->and($conversation->messages()->count())->toBe(4);
})->with([Conversation::REPLAY, Conversation::THREAD]);

test('a run paused by a server tool keeps the paused reply when the next one never matched its schema, and goes on without a message', function (string $mode) {
    // composed: the pause_turn page's flow, its search finished, in the default fake's envelope
    $paused = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'pause_turn', 'content' => [Blocks::serverToolUse(), Blocks::webSearchToolResult()]]);
    $failed = CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'schema_enforcement_failed', 'content' => []]);
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    Anthropic::fake([$paused, $failed, conversationAnswer()]);
    $conversation = Conversation::start([...conversationParameters(), 'tools' => $tools], mode: $mode);

    expect($conversation->runTools($tools, 'What is new?')->stop_reason)->toBe('schema_enforcement_failed')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant'])
        ->and(Conversation::query()->findOrFail($conversation->id)->runTools($tools)->stop_reason)->toBe('end_turn')
        ->and(array_column(conversationRequests()[2]['messages'], 'role'))->toBe(['user', 'assistant']);
})->with([Conversation::REPLAY, Conversation::THREAD]);

test('a turn whose first reply never matched its schema stores nothing of it, so the caller sends its message again', function (string $mode, Closure $turn, bool $streamed) {
    $scripted = fn (CreateResponse $reply): CreateResponse|StreamResponse => $streamed ? CreateStreamedResponse::fake($reply) : $reply;
    $failed = CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'stop_reason' => 'schema_enforcement_failed', 'content' => []]);
    Anthropic::fake([conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL'), $scripted($failed), $scripted(conversationAnswer())]);
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    $conversation = Conversation::start([...conversationParameters(), 'tools' => $tools], mode: $mode);
    $conversation->send('Hello');

    expect($turn($conversation, $tools)->stop_reason)->toBe('schema_enforcement_failed')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant']);

    $turn(Conversation::query()->findOrFail($conversation->id), $tools);
    $requests = conversationRequests();

    expect(array_column($requests[2]['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($conversation->messages()->count())->toBe(4);
})->with([Conversation::REPLAY, Conversation::THREAD])->with([
    'send()' => [fn (Conversation $conversation, array $tools) => $conversation->send('And again'), false],
    'stream()' => [fn (Conversation $conversation, array $tools) => $conversation->stream('And again')->finalMessage(), true],
    'runTools()' => [fn (Conversation $conversation, array $tools) => $conversation->runTools($tools, 'And again'), false],
]);

test('a call nothing answered never keeps a conversation from going on', function (Closure $turn, CreateResponse|StreamResponse $reply) {
    Anthropic::fake([$reply, conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());
    $turn($conversation);
    $stored = $conversation->messages()->get()[1];

    Conversation::query()->findOrFail($conversation->id)->send('And again');

    expect(conversationRequests()[1]['messages'])->toBe([
        ['role' => 'user', 'content' => 'Hello'],
        ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Let me check.']]],
        ['role' => 'user', 'content' => 'And again'],
    ])
        // the row holds what arrived
        ->and($stored->content)->toHaveCount(2)
        ->and($stored->partial)->toBeTrue();
})->with(function (): array {
    // composed: the streaming page's opening event, the reply dropped while its web search runs
    $dropped = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => Blocks::text('Let me check.')],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => Blocks::serverToolUse()],
        ['type' => 'content_block_stop', 'index' => 1],
    ]);
    $cut = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'max_tokens', 'content' => [Blocks::text('Let me check.'), Blocks::toolUse('get_time')]]);

    return [
        'a stream that ended during a web search' => [fn (Conversation $conversation) => $conversation->stream('Hello')->finalText(), $dropped],
        'a run out of tokens on a call' => [fn (Conversation $conversation) => $conversation->runTools([], 'Hello'), $cut],
    ];
});

test('a run that fails as it tries a cut reply\'s turn again keeps the reply', function () {
    Anthropic::fake([CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'max_tokens', 'content' => [Blocks::text('Let me check.'), Blocks::toolUse('get_time')]]), OverloadedException::fake()]);
    $conversation = Conversation::start(conversationParameters());
    $conversation->runTools([], 'Hello');

    expect(fn () => $conversation->runTools([]))->toThrow(OverloadedException::class)
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant'])
        ->and($conversation->fresh()?->turn)->toBe(1);
});

test('a run that fails throws its own exception when the database is gone too', function () {
    $conversation = Conversation::start(conversationParameters());
    Anthropic::fake()->respondTo([Messages::class, 'create'], function () use ($conversation): CreateResponse {
        if ($conversation->messages()->count() === 0 && count(Anthropic::sent(Messages::class)) < 2) {
            return CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_time')]]);
        }

        Schema::drop('anthropic_conversation_messages');

        throw OverloadedException::fake();
    });

    expect(fn () => $conversation->runTools([Anthropic::tool(fn (): string => '12:00', name: 'get_time')], 'What time is it?'))->toThrow(OverloadedException::class);
});

test('a connection that names no database takes turns too', function () {
    Anthropic::fake([conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());
    DB::connection()->setDatabaseName(null);

    expect($conversation->send('Hello')->stop_reason)->toBe('end_turn');
});

test('a message keeps every key it was sent with', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer()]);
    // the Messages reference's fields of a system message, one of them without content
    $messages = [
        ['role' => 'user', 'content' => 'Hello'],
        ['role' => 'system', 'content' => 'It is noon.', 'clear_at' => 'next_user_message'],
        ['role' => 'system', 'output_config' => ['effort' => 'low']],
    ];
    $conversation = Conversation::start(conversationParameters());
    $conversation->send($messages);

    Conversation::query()->findOrFail($conversation->id)->send('And again');

    expect(array_slice(conversationRequests()[1]['messages'], 0, 3))->toBe($messages)
        ->and($conversation->messages()->get()[1]->extra)->toBe(['clear_at' => 'next_user_message'])
        // the second turn found the first one's rows unchanged
        ->and($conversation->messages()->pluck('turn')->all())->toBe([1, 1, 1, 1, 2, 2]);
});

test('a conversation lives on its owner\'s database connection, whatever the default one holds', function () {
    $migration = fn () => (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
    $database = (string) tempnam(sys_get_temp_dir(), 'anthropic');
    config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true]]);
    $default = DB::getDefaultConnection();
    // the default connection's own conversation 1, which another owner's turn must leave alone
    Conversation::start([...conversationParameters(), 'system' => 'Another owner\'s prompt.']);
    DB::setDefaultConnection('tenant');
    $migration();
    DB::setDefaultConnection($default);
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer()]);
    $user = conversationUser()->setConnection('tenant');

    $started = $user->startClaudeConversation(conversationParameters());
    $conversation = $user->claudeConversations()->findOrFail($started->id);
    // a turn of the default connection's conversation 1 doesn't hold this one up
    config(['anthropic.conversations.wait_seconds' => 1]);
    Cache::lock(conversationLockName(Conversation::query()->findOrFail(1)), 10)->get();
    $conversation->send('Hello');
    $fork = $conversation->fork();
    $fork->send('And again');

    expect($started->id)->toBe(1)
        ->and(array_column(conversationRequests(), 'system'))->toBe(['Answer in one short sentence.', 'Answer in one short sentence.'])
        ->and(DB::connection($default)->table('anthropic_conversations')->pluck('turn')->all())->toBe([0])
        ->and(DB::connection($default)->table('anthropic_conversation_messages')->count())->toBe(0)
        ->and(DB::connection('tenant')->table('anthropic_conversations')->pluck('turn')->all())->toBe([1, 2])
        ->and(DB::connection('tenant')->table('anthropic_conversation_messages')->count())->toBe(6);

    // model:prune reads the class's own connection: Conversation's is the default one, a subclass's this one
    config(['anthropic.conversations.prune_after_days' => 30]);
    DB::connection('tenant')->table('anthropic_conversations')->where('id', 1)->update(['updated_at' => now()->subDays(40)]);
    $this->artisan('model:prune', ['--model' => [Conversation::class]])->assertSuccessful();
    $kept = DB::connection('tenant')->table('anthropic_conversations')->count();
    $this->artisan('model:prune', ['--model' => [TenantConversation::class]])->assertSuccessful();

    expect($kept)->toBe(2)
        ->and(DB::connection('tenant')->table('anthropic_conversations')->pluck('id')->all())->toBe([$fork->id])
        ->and(DB::connection('tenant')->table('anthropic_conversation_messages')->count())->toBe(4);

    DB::purge('tenant');
    @unlink($database);
});

test('a turn reads the conversation from the write connection, never from a replica behind it', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU')]);
    $conversation = Conversation::start(conversationParameters());
    // a replica that has nothing yet
    DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

    $conversation->send('Hello');
    DB::connection()->setReadPdo(DB::connection()->getPdo());

    expect($conversation->messages()->count())->toBe(2);
});

test('a turn leaves what the app set on the conversation to be saved', function () {
    Anthropic::fake([conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());

    $conversation->forked_at = 3;
    $conversation->send('Hello');
    $dirty = $conversation->getDirty();
    $conversation->save();

    expect($dirty)->toBe(['forked_at' => 3])
        ->and($conversation->fresh()?->forked_at)->toBe(3);
});

test('a turn deletes no row when it only adds, and one a deadlock stops is stored again', function () {
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());
    $statements = [];
    $deadlocks = 0;
    DB::listen(function ($query) use (&$statements, &$deadlocks): void {
        $statements[] = strtok($query->sql, ' ');

        if (str_starts_with($query->sql, 'insert into "anthropic_conversation_messages"') && $deadlocks++ === 0) {
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    $conversation->send('Hello');
    $conversation->send('And again');

    expect($statements)->not->toContain('delete')
        ->and($deadlocks)->toBe(3)
        ->and(Anthropic::sent(Messages::class))->toHaveCount(2)
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant'])
        ->and($conversation->fresh()?->turn)->toBe(2);
});

test('a turn on a conversation deleted meanwhile sends no request, and a conversation\'s JSON leaves its state out', function () {
    $conversation = Conversation::start(conversationParameters());
    $json = $conversation->toJson();
    Conversation::query()->whereKey($conversation->id)->delete();

    expect(fn () => $conversation->send('Hello'))->toThrow(ModelNotFoundException::class)
        ->and(Anthropic::sent(Messages::class))->toBe([])
        ->and($json)->toContain('"mode":"replay"')->not->toContain('one short sentence');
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

    expect(BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-conversation-migrations'))->toHaveCount(2)
        ->and(array_keys(BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-migrations'))[0])->not->toContain('conversations')
        ->and(fn () => $conversation->send('Hello'))->toThrow(InvalidArgumentException::class, 'A conversation turn needs a cache store that can lock')
        ->and(fn () => Conversation::start(conversationParameters(), mode: 'stateless'))->toThrow(InvalidArgumentException::class, "A conversation's mode is replay or thread, [stateless] given.");
});

/**
 * A reply that calls `get_time`, its other blocks before the call.
 *
 * @param  list<array<string, mixed>>  $before
 */
function conversationCall(string $id, string $call = 'toolu_01A09q90qw90lq917835lq9', array $before = []): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'stop_reason' => 'tool_use', 'content' => [...$before, Blocks::toolUse('get_time', [], $call)]]);
}

function conversationRefusal(): CreateResponse
{
    return CreateResponse::fake(['id' => 'msg_01Aq9w938a90dw8q', 'stop_reason' => 'refusal', 'content' => []]);
}

/**
 * A reply whose stream is dropped after its first text.
 */
function conversationCutStream(): StreamResponse
{
    return CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => Blocks::text('Let me check.')],
        ['type' => 'content_block_stop', 'index' => 0],
    ]);
}

test('a refusal takes off what the turn sent without being given it, so later turns go through', function (string $mode, array $replies, Closure $turns, array $kept) {
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    // a stream reads once, so each mode gets its own
    Anthropic::fake([...array_map(fn (mixed $reply): mixed => $reply instanceof Closure ? $reply() : $reply, $replies), conversationAnswer()]);
    // the history a conversation starts with is the app's
    $started = [['role' => 'user', 'content' => 'Hello'], ['role' => 'assistant', 'content' => 'Hello!']];
    $conversation = Conversation::start([...conversationParameters(), 'messages' => $started, 'tools' => $tools], mode: $mode);

    expect($turns($conversation, $tools)->stop_reason)->toBe('refusal');

    Conversation::query()->findOrFail($conversation->id)->send('And again');
    $requests = conversationRequests();
    $next = end($requests);

    expect($requests)->toHaveCount(count($replies) + 1)
        ->and(array_slice($next['messages'], 0, 2))->toBe($started)
        ->and(array_map(fn (array $message): string => is_string($message['content']) ? $message['content'] : $message['content'][0]['type'], array_slice($next['messages'], 2)))->toBe([...$kept, 'And again'])
        ->and($next['thread'] ?? null)->toBe($mode === Conversation::THREAD ? ['type' => 'create'] : null);
})->with([Conversation::REPLAY, Conversation::THREAD])->with(function (): array {
    $asked = 'What time is it?';
    $failed = fn (Closure $refused): Closure => function (Conversation $conversation, array $tools) use ($refused, $asked): CreateResponse {
        rescue(fn () => $conversation->runTools($tools, $asked), report: false);

        return $refused($conversation, $tools);
    };
    $first = conversationCall('msg_011CgZT9wyRuVTS1vFiVBniU');
    $second = conversationCall('msg_01XFDUDYJgAACzvnptvVoYEL', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6');
    $searched = Blocks::serverToolUse();
    $cut = fn (Closure $refused): Closure => function (Conversation $conversation, array $tools) use ($refused): CreateResponse {
        $conversation->stream('Something Claude refuses')->finalText();

        return $refused($conversation, $tools);
    };

    return [
        // a run that failed left its results waiting; the call they answer goes with them
        'a failed run, gone on with' => [[$first, OverloadedException::fake(), conversationRefusal()], $failed(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)), [$asked]],
        'a failed run, then a message' => [[$first, OverloadedException::fake(), conversationRefusal()], $failed(fn (Conversation $conversation) => $conversation->send('Go on')), [$asked]],
        'a failed run, then a run with a message' => [[$first, OverloadedException::fake(), conversationRefusal()], $failed(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools, 'Go on')), [$asked]],
        'a failed run, then a stream' => [[$first, OverloadedException::fake(), fn (): StreamResponse => CreateStreamedResponse::fake(conversationRefusal())], $failed(fn (Conversation $conversation) => $conversation->stream()->finalMessage()), [$asked]],
        'a failed run of two rounds' => [[$first, $second, OverloadedException::fake(), conversationRefusal()], $failed(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)), [$asked, 'tool_use', 'tool_result']],
        // the results a run went on with were accepted, so they wait as before it
        'a failed run whose next round is refused' => [[$first, OverloadedException::fake(), $second, conversationRefusal()], $failed(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)), [$asked, 'tool_use', 'tool_result']],
        // composed: a search still running beside the call, its result in the next round, which goes
        'a server tool\'s call answered in the next round' => [
            [conversationCall('msg_011CgZT9wyRuVTS1vFiVBniU', before: [$searched]), conversationCall('msg_01XFDUDYJgAACzvnptvVoYEL', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', [Blocks::webSearchToolResult()]), OverloadedException::fake(), conversationRefusal()],
            $failed(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)),
            [$asked],
        ],
        // composed: the pause_turn page's flow, paused twice, its first search done
        'a turn paused twice' => [[
            CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'pause_turn', 'content' => [$searched, Blocks::webSearchToolResult()]]),
            CreateResponse::fake(['id' => 'msg_01XFDUDYJgAACzvnptvVoYEL', 'stop_reason' => 'pause_turn', 'content' => [$searched]]),
            conversationRefusal(),
        ], function (Conversation $conversation): CreateResponse {
            $conversation->send('What is new?');
            $conversation->send();

            return $conversation->send();
        }, ['What is new?', 'server_tool_use']],
        // composed: a threshold compaction set to pause after it, before the message was answered
        'a turn paused by a compaction' => [[
            CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'compaction', 'content' => [['type' => 'compaction', 'content' => 'The user asked about the weather in Paris and a sum.']]]),
            conversationRefusal(),
        ], function (Conversation $conversation): CreateResponse {
            $conversation->send('Something Claude refuses');

            return $conversation->send();
        }, []],
        'a cut-off stream sent again' => [[conversationCutStream(...), conversationRefusal()], $cut(fn (Conversation $conversation) => $conversation->send()), []],
        'a cut-off stream sent again by a run' => [[conversationCutStream(...), conversationRefusal()], $cut(fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)), []],
    ];
});

test('a refused message leaves the conversation as it was: every exchange, a paused turn, a cut-off one, a call it answered', function (CreateResponse|StreamResponse $reply, Closure $turn, array|string $refused) {
    Anthropic::fake([conversationAnswer('msg_01XFDUDYJgAACzvnptvVoYEL'), $reply, conversationRefusal()]);
    $conversation = Conversation::start(conversationParameters());
    $conversation->send('Hello');
    $turn($conversation);
    $rows = $conversation->messages()->toBase()->get(['position', 'content', 'response', 'partial', 'turn'])->all();

    $conversation->send($refused);

    expect($rows)->toHaveCount(4)
        ->and($conversation->messages()->toBase()->get(['position', 'content', 'response', 'partial', 'turn'])->all())->toEqual($rows);
})->with(function (): array {
    $send = fn (Conversation $conversation) => $conversation->send('And again');

    return [
        'a finished exchange' => [conversationAnswer(), $send, 'Something Claude refuses'],
        'a paused turn' => [CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'pause_turn', 'content' => [Blocks::serverToolUse(), Blocks::webSearchToolResult()]]), $send, 'Something Claude refuses'],
        'a cut-off turn' => [conversationCutStream(), fn (Conversation $conversation) => $conversation->stream('And again')->finalText(), 'Something Claude refuses'],
        // a tool that asks the user: the call waits for another answer
        'an answer to a call' => [conversationCall('msg_011CgZT9wyRuVTS1vFiVBniU', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'), $send, conversationTimeResult()],
    ];
});

test('a refusal never takes the history a conversation started with, in a fork of it either', function () {
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    Anthropic::fake([conversationRefusal(), conversationRefusal(), conversationAnswer(), conversationCall('msg_011CgZT9wyRuVTS1vFiVBniU'), OverloadedException::fake(), conversationRefusal()]);
    // composed: a history of the app's that ends with its tool's result, the call in a reply it got elsewhere
    $history = [['role' => 'user', 'content' => 'Hello'], conversationCall('msg_01XFDUDYJgAACzvnptvVoYEL', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'), conversationTimeResult()];
    $conversation = Conversation::start([...conversationParameters(), 'messages' => $history, 'tools' => $tools]);
    $roles = fn (Conversation $conversation): array => $conversation->messages()->pluck('role')->all();
    $conversation->send();
    $fork = $conversation->fork()->fork();
    $fork->send();
    $started = [$roles($conversation), $roles($fork)];

    $conversation->send();
    rescue(fn () => $conversation->runTools($tools, 'What time is it?'), report: false);
    $later = $conversation->fork();
    $waiting = $roles($later);
    $later->runTools($tools);

    expect($started)->toBe([['user', 'assistant', 'user'], ['user', 'assistant', 'user']])
        ->and($waiting)->toBe(['user', 'assistant', 'user', 'assistant', 'user', 'assistant', 'user'])
        // the fork goes on as its source would, each message with the turn that stored it
        ->and($later->messages()->pluck('turn')->all())->toBe([0, 0, 0, 2, 3])
        ->and($roles($conversation))->toBe($waiting);
});

test('a chat whose every reply is a call loses nothing but the refused answer', function () {
    $call = fn (int $number): CreateResponse => conversationCall("msg_{$number}", "toolu_{$number}");
    $answer = fn (int $number): array => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => "toolu_{$number}", 'content' => "Answer {$number}"]]];
    Anthropic::fake([$call(1), $call(2), $call(3), conversationRefusal(), conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());
    $conversation->send('Ask me what you need.');
    $conversation->send($answer(1));
    $conversation->send($answer(2));
    $conversation->send($answer(3));

    expect($conversation->messages()->count())->toBe(6)
        ->and($conversation->send($answer(3))->stop_reason)->toBe('end_turn');
});

test('a subclass keeps its messages under the same key and forks as itself, whatever its query loaded', function () {
    $class = new class extends Conversation
    {
        protected $withCount = ['messages'];
    };
    $name = $class::class;
    Anthropic::fake([conversationAnswer('msg_011CgZT9wyRuVTS1vFiVBniU'), conversationAnswer()]);
    $conversation = $name::start(conversationParameters(), mode: Conversation::THREAD);
    $conversation->send('Hello');
    $loaded = $name::query()->findOrFail($conversation->id);
    $fork = $loaded->fork();
    // a query that read some of the columns only
    Model::preventAccessingMissingAttributes();

    try {
        $partial = Conversation::query()->select('id')->findOrFail($conversation->id)->fork();
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect($loaded->messages_count)->toBe(2)
        ->and($fork)->toBeInstanceOf($name)
        ->and($fork->messages()->count())->toBe(2)
        ->and($fork->fresh()?->mode)->toBe(Conversation::THREAD)
        ->and($partial->fresh()?->mode)->toBe(Conversation::THREAD)
        ->and($fork->send('And again')->id)->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF');
});

test('request input can fill a column of the app\'s, never one of the package\'s', function () {
    Schema::table('anthropic_conversations', fn ($table) => $table->string('title')->nullable());
    Anthropic::fake([conversationAnswer()]);
    // a class of its own: Eloquent remembers a class's columns, which another test read without this one
    $conversation = (new class extends Conversation {})::start(conversationParameters(), conversationUser());
    $conversation->send('Hello');
    // the update sets updated_at itself
    $this->freezeTime();
    $conversation->touch();
    $before = $conversation->fresh()?->getAttributes();
    $conversation->update(['title' => 'An order', 'owner_type' => 'admin', 'owner_id' => 1, 'anthropic_connection' => 'other', 'mode' => 'thread', 'state' => '{}', 'turn' => 9, 'forked_from_id' => 3, 'forked_at' => 3, 'id' => 99, 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
    $message = $conversation->messages()->firstOrFail();
    $message->update(['content' => 'Something else', 'conversation_id' => 2, 'role' => 'assistant']);

    expect((array) $conversation->fresh()?->getAttributes())->toBe([...(array) $before, 'title' => 'An order'])
        ->and($message->fresh()?->content)->toBe('Hello')
        ->and($message->fresh()?->role)->toBe('user');
});

test('a conversation goes through its Anthropic connection, keeps a float a float, and stores no MCP token', function () {
    config(['anthropic.connections.support' => ['api_key' => 'sk-ant-support']]);
    // composed: a tool call with a whole number written as a float, as Claude can write one
    $call = CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('convert', ['amount' => 20.0])]]);
    Anthropic::fake([$call, conversationAnswer()]);
    $server = ['type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse', 'name' => 'example-mcp', 'authorization_token' => 'YOUR_TOKEN'];
    $conversation = Conversation::start([...conversationParameters(), 'mcp_servers' => [$server]], connection: 'support');
    $conversation->send('Convert 20 dollars', ['mcp_servers' => [$server]]);
    $rows = DB::table('anthropic_conversation_messages')->pluck('content')->implode('');

    Conversation::query()->findOrFail($conversation->id)->send([['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '18']]]]);

    Anthropic::assertSentOn('support', Messages::class, 2);
    expect(conversationRequests()[0]['mcp_servers'][0]['authorization_token'])->toBe('YOUR_TOKEN')
        ->and((string) DB::table('anthropic_conversations')->value('state'))->toContain('example-mcp')->not->toContain('YOUR_TOKEN')
        ->and($rows)->toContain('"amount":20.0');
});

test('the migration\'s names fit MySQL\'s 64 characters under a table prefix', function () {
    config(['database.connections.prefixed' => ['driver' => 'mysql', 'host' => 'none.invalid', 'database' => 'app', 'username' => 'app', 'password' => '', 'prefix' => 'customer_portal_app_', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('prefixed');

    try {
        $queries = DB::connection('prefixed')->pretend(function (): void {
            (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
            (require __DIR__.'/../database/conversation-results/2026_12_23_000000_create_anthropic_conversation_results_table.php')->up();
        });
    } finally {
        DB::setDefaultConnection($default);
    }

    preg_match_all('/(?:constraint|unique|index) `([^`]+)`/', implode("\n", array_column($queries, 'query')), $names);

    expect($names[1])->toHaveCount(7)
        ->toContain('customer_portal_app_anthropic_messages_position_unique', 'customer_portal_app_anthropic_messages_conversation_foreign', 'customer_portal_app_anthropic_results_conversation_index')
        ->and(max(array_map(strlen(...), $names[1])))->toBeLessThanOrEqual(64);
});

test('a system message whose stream was cut off before any output never keeps the next message from going', function () {
    $dropped = CreateStreamedResponse::fake([['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]]]);
    Anthropic::fake([$dropped, conversationAnswer()]);
    $conversation = Conversation::start(conversationParameters());
    iterator_to_array($conversation->stream([['role' => 'user', 'content' => 'Hello'], ['role' => 'system', 'content' => 'The customer upgraded to the Pro plan.']]));

    Conversation::query()->findOrFail($conversation->id)->send('And again');

    expect(array_column(conversationRequests()[1]['messages'], 'content'))->toBe(['Hello', 'And again', 'The customer upgraded to the Pro plan.'])
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'system', 'user', 'assistant']);
});
