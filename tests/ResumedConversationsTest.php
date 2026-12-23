<?php

declare(strict_types=1);

use Anthropic\Exceptions\OverloadedException;
use Anthropic\Laravel\Conversations\Conversation;
use Anthropic\Laravel\Events\ToolCalled;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\Enums\OverrideStrategy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

const CONVERSATION_ASK = ['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'];

/**
 * A reply that stopped early with resumption on, in the default fake's envelope: the docs' paused response's cut text and
 * token, with these blocks whole.
 *
 * @param  list<array<string, mixed>>  $blocks
 */
function stoppedReply(string $id, ?string $token, array $blocks = [], string $stop = 'max_tokens', ?string $cut = 'An ind'): CreateResponse
{
    return CreateResponse::fake([
        'id' => $id, 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => $blocks,
        'incomplete_content' => $cut === null ? [] : [['type' => 'incomplete_text', 'text' => $cut, 'citations' => null]],
        'stop_reason' => $stop, 'stop_sequence' => null,
        'stop_details' => ['type' => $stop, 'resumption' => $token === null ? ['type' => 'unavailable'] : ['type' => 'available', 'token' => $token]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
    ], strategy: OverrideStrategy::Replace);
}

function wholeReply(string $id, string $text = 'An index speeds up reads.', string $stop = 'end_turn', array $blocks = []): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [...($text === '' ? [] : [Blocks::text($text)]), ...$blocks], 'stop_reason' => $stop]);
}

function resumableConversation(string $mode, array $parameters = []): Conversation
{
    return Conversation::start([
        'model' => 'claude-opus-5-6', 'max_tokens' => 32768,
        'resumption' => ['type' => 'enabled'], 'betas' => ['resumption-2026-10-08'], ...$parameters,
    ], mode: $mode);
}

/**
 * @return list<array<string, mixed>>
 */
function resumedRequests(): array
{
    return array_map(fn ($request): array => $request->args()[0], Anthropic::sent(Messages::class));
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test']);
    (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
});

dataset('conversation modes', [Conversation::REPLAY, Conversation::THREAD]);

test('a stored conversation goes on with a turn that stopped early, in another request', function (string $mode, bool $streamed) {
    $replies = [stoppedReply('msg_1', 'token-1', [Blocks::thinking('Plan it.')]), wholeReply('msg_2'), wholeReply('msg_3')];
    Anthropic::fake(array_map(fn (CreateResponse $reply) => $streamed ? CreateStreamedResponse::fake($reply) : $reply, $replies));
    $turn = fn (Conversation $conversation, ?string $message, array $parameters = []): CreateResponse => $streamed ? $conversation->stream($message, $parameters)->finalMessage() : $conversation->send($message, $parameters);
    $conversation = resumableConversation($mode);

    expect($turn($conversation, CONVERSATION_ASK['content'], ['temperature' => 0.5])->resumptionToken())->toBe('token-1');

    $later = Conversation::query()->findOrFail($conversation->id);
    expect($later->thread()->isPaused())->toBeTrue();
    $turn($later, null);
    $turn($later, 'And hash indexes?');
    [, $resuming, $next] = resumedRequests();

    expect($resuming['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($resuming['temperature'])->toBe(0.5)
        ->and($resuming['messages'])->toBe($mode === Conversation::THREAD ? [] : [CONVERSATION_ASK, ['role' => 'assistant', 'content' => [Blocks::thinking('Plan it.')]]])
        ->and($next['resumption'])->toBe(['type' => 'enabled'])
        ->and($next)->not->toHaveKey('temperature')
        ->and($later->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'assistant', 'user', 'assistant'])
        // the rows of the turn stay as they were stored
        ->and($later->messages()->pluck('turn')->all())->toBe([1, 1, 2, 3, 3]);
})->with('conversation modes')->with(['whole' => [false], 'streamed' => [true]]);

test('a message after a reply cut with nothing whole has the text it was cut in, in every later turn too', function (string $mode) {
    Anthropic::fake([stoppedReply('msg_1', null), wholeReply('msg_2'), wholeReply('msg_3')]);
    $conversation = resumableConversation($mode);
    $conversation->send(CONVERSATION_ASK['content']);
    Conversation::query()->findOrFail($conversation->id)->send('Go on.');
    $cut = ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'An ind']]];

    expect(resumedRequests()[1]['messages'])->toBe([CONVERSATION_ASK, $cut, ['role' => 'user', 'content' => 'Go on.']]);

    if ($mode === Conversation::REPLAY) {
        Conversation::query()->findOrFail($conversation->id)->send('Thanks.');
        expect(resumedRequests()[2]['messages'][1])->toBe($cut);
    }
})->with('conversation modes');

test('a run over a paused conversation resumes it first, with the fields of the run that stopped, and answers every part\'s calls once', function (string $mode) {
    $ran = 0;
    $tools = [Anthropic::tool(function () use (&$ran): string {
        $ran++;

        return '12:00';
    }, name: 'get_time')];
    Anthropic::fake([
        stoppedReply('msg_1', 'token-1', [Blocks::toolUse('get_time', [], 'toolu_1')]),
        wholeReply('msg_2', stop: 'tool_use', blocks: [Blocks::toolUse('get_time', [], 'toolu_2')]),
        wholeReply('msg_3', 'It is noon.'),
    ]);
    $conversation = resumableConversation($mode, ['tools' => $tools]);
    $conversation->runTools($tools, 'What time is it?', ['temperature' => 0.5, 'max_tokens' => 40000]);
    expect($ran)->toBe(0);

    $reply = Conversation::query()->findOrFail($conversation->id)->runTools($tools);
    [, $resuming, $results] = resumedRequests();
    $answers = end($results['messages']);

    expect($reply->content[0]->text)->toBe('It is noon.')
        ->and($resuming['resumption']['token'])->toBe('token-1')
        ->and($resuming['temperature'])->toBe(0.5)
        ->and($resuming['max_tokens'])->toBe(40000)
        ->and($results)->not->toHaveKey('temperature')
        ->and(array_column($answers['content'], 'tool_use_id'))->toBe(['toolu_1', 'toolu_2'])
        ->and($ran)->toBe(2)
        // the run's own fields never became the conversation's
        ->and(json_decode($conversation->fresh()->state, true)['parameters'])->not->toHaveKey('temperature');
})->with('conversation modes');

test('a refused resume takes the paused turn back and leaves the conversation as it was before it', function (string $mode, array $replies, Closure $resume) {
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    Anthropic::fake([wholeReply('msg_0', 'Hello!'), ...array_map(fn (Closure $reply): CreateResponse => $reply(), $replies), CreateResponse::fake(['id' => 'msg_9', 'stop_reason' => 'refusal', 'content' => []]), wholeReply('msg_10')]);
    $conversation = resumableConversation($mode, ['tools' => $tools]);
    $conversation->send('Hello');
    $conversation->runTools($tools, 'Something Claude refuses');

    expect($resume($conversation, $tools)->stop_reason)->toBe('refusal')
        ->and($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_0']);

    $conversation->send('And again');
    $requests = resumedRequests();
    expect(end($requests)['messages'])->toHaveCount(3);
})->with('conversation modes')->with([
    'by a message without one' => [[fn () => stoppedReply('msg_1', 'token-1')], fn (Conversation $conversation) => $conversation->send()],
    'by a run' => [[fn () => stoppedReply('msg_1', 'token-1')], fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)],
    'by a run that paused again first' => [[fn () => stoppedReply('msg_1', 'token-1'), fn () => stoppedReply('msg_2', 'token-2', [Blocks::serverToolUse()], 'pause_turn', null)], fn (Conversation $conversation, array $tools) => $conversation->runTools($tools)],
]);

test('a run that fails before a resumed turn\'s calls are answered keeps the paused part, to resume from again', function (string $mode) {
    $tools = [Anthropic::tool(fn (): string => '12:00', name: 'get_time')];
    // the last part of the turn holds no call of its own
    Anthropic::fake([stoppedReply('msg_1', 'token-1', [Blocks::toolUse('get_time', [], 'toolu_1')]), wholeReply('msg_2', stop: 'tool_use'), wholeReply('msg_3', stop: 'tool_use'), wholeReply('msg_4')]);
    $conversation = resumableConversation($mode, ['tools' => $tools]);
    $conversation->runTools($tools, 'What time is it?');
    $fails = true;
    Event::listen(function (ToolCalled $event) use (&$fails): void {
        $fails && throw new RuntimeException('The queue is down.');
    });

    expect(fn () => $conversation->runTools($tools))->toThrow(RuntimeException::class, 'The queue is down.')
        ->and($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_1']);

    $fails = false;
    $conversation->runTools($tools);

    expect(resumedRequests()[2]['resumption']['token'])->toBe('token-1')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'assistant', 'user', 'assistant']);
})->with('conversation modes');

test('a run that fails as it resumes leaves the conversation paused', function (string $mode) {
    Anthropic::fake([stoppedReply('msg_1', 'token-1'), OverloadedException::fake(), wholeReply('msg_2')]);
    $conversation = resumableConversation($mode);
    $conversation->send(CONVERSATION_ASK['content']);

    expect(fn () => $conversation->runTools([]))->toThrow(OverloadedException::class)
        ->and($conversation->fresh()->turn)->toBe(1);

    $conversation->send();
    expect(resumedRequests()[2]['resumption']['token'])->toBe('token-1');
})->with('conversation modes');

test('a conversation cut on a call with resumption on answers it when a message comes, in its rows too', function (string $mode) {
    Anthropic::fake([stoppedReply('msg_1', null, [Blocks::toolUse('get_time', [], 'toolu_1')], cut: null), wholeReply('msg_2')]);
    $conversation = resumableConversation($mode);
    $conversation->send('What time is it?');
    $conversation->send('Never mind.');
    $answer = $conversation->messages()->get()[2]->content[0];

    expect($answer)->toMatchArray(['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'is_error' => true])
        ->and(resumedRequests()[1]['messages'])->toHaveCount($mode === Conversation::THREAD ? 2 : 4)
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'user', 'assistant']);
})->with('conversation modes');

test('a refused run leaves a turn paused before it with the fields that turn was given', function (string $mode) {
    Anthropic::fake([stoppedReply('msg_1', 'token-1'), CreateResponse::fake(['id' => 'msg_9', 'stop_reason' => 'refusal', 'content' => []]), wholeReply('msg_2')]);
    $conversation = resumableConversation($mode, ['service_tier' => 'auto']);
    $conversation->send(CONVERSATION_ASK['content'], ['temperature' => 0.5]);
    $conversation->runTools([], 'Something Claude refuses', ['temperature' => 0.9, 'service_tier' => 'standard_only']);
    $conversation->send();

    expect(resumedRequests()[2]['resumption']['token'])->toBe('token-1')
        ->and(resumedRequests()[2]['temperature'])->toBe(0.5)
        ->and(resumedRequests()[2]['service_tier'])->toBe('auto');
})->with('conversation modes');

test('a conversation on a connection with max_resumes finishes its turns by itself, and goes on by hand after the limit', function (string $mode, Closure $turn) {
    config(['anthropic.max_resumes' => 1, 'anthropic.http.laravel_client' => true]);
    $answers = [stoppedReply('msg_1', 'token-1'), stoppedReply('msg_2', 'token-2'), wholeReply('msg_3'), wholeReply('msg_4')];
    Http::fake(['*' => function () use (&$answers) {
        return Http::response(array_shift($answers)->toArray());
    }]);
    $conversation = Conversation::start(['model' => 'claude-opus-5-6', 'max_tokens' => 32768], mode: $mode);

    expect($turn($conversation, CONVERSATION_ASK['content'])->resumptionToken())->toBe('token-2');
    $turn(Conversation::query()->findOrFail($conversation->id), null);
    $turn($conversation, 'And hash indexes?');

    $sent = Http::recorded()->map(fn (array $pair): ?string => $pair[0]->data()['resumption']['token'] ?? null)->all();
    expect($sent)->toBe([null, 'token-1', 'token-2', null])
        ->and($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_2', 'msg_3', null, 'msg_4']);
})->with('conversation modes')->with([
    'send()' => [fn (Conversation $conversation, ?string $message) => $conversation->send($message)],
    'runTools()' => [fn (Conversation $conversation, ?string $message) => $conversation->runTools([], $message)],
]);

test('a refused run takes back a turn cut for good that it tried again, and a paused one whose resume was dropped', function (string $mode, bool $dropped) {
    $cutStream = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-opus-5-6', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => Blocks::text('An index speeds up reads.')],
        ['type' => 'content_block_stop', 'index' => 0],
    ]);
    $refusal = fn () => CreateResponse::fake(['id' => 'msg_9', 'stop_reason' => 'refusal', 'content' => []]);
    Anthropic::fake([wholeReply('msg_0', 'Hello!'), stoppedReply('msg_1', $dropped ? 'token-1' : null), ...($dropped ? [$cutStream] : []), $refusal()]);
    $conversation = resumableConversation($mode);
    $conversation->send('Hello');
    $conversation->send('Something Claude refuses');

    if ($dropped) {
        $conversation->stream()->finalText();
        expect($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_0', null, 'msg_1', 'msg_2']);
    }

    $conversation->runTools([]);

    expect($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_0'])
        ->and($conversation->thread()->isPaused())->toBeFalse();
})->with('conversation modes')->with(['cut with no token' => [false], 'a dropped resume' => [true]]);

test('a turn paused twice with no token stays with resumption off', function (string $mode) {
    $paused = CreateResponse::fake(['id' => 'msg_2', 'stop_reason' => 'pause_turn', 'content' => [Blocks::serverToolUse()]]);
    Anthropic::fake([stoppedReply('msg_1', null, [Blocks::serverToolUse(), Blocks::webSearchToolResult()], 'pause_turn', null), $paused, wholeReply('msg_3')]);
    $conversation = resumableConversation($mode);
    $conversation->runTools([], 'What is new?');

    expect(array_column(array_column(resumedRequests(), 'resumption'), 'type'))->toBe(['enabled', 'disabled', 'disabled']);
})->with('conversation modes');

test('a refused compaction leaves the conversation\'s last turn, paused or cut', function (?string $token) {
    Anthropic::fake([stoppedReply('msg_1', $token), CreateResponse::fake(['id' => 'msg_9', 'stop_reason' => 'refusal', 'content' => []])]);
    $conversation = resumableConversation(Conversation::REPLAY);
    $conversation->send(CONVERSATION_ASK['content']);
    $conversation->send(null, ['compaction' => ['type' => 'summarize']]);

    expect($conversation->messages()->pluck('response_id')->all())->toBe([null, 'msg_1'])
        ->and($conversation->thread()->isPaused())->toBe($token !== null);
})->with(['paused' => ['token-1'], 'cut with no token' => [null]]);
