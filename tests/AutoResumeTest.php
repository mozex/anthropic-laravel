<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException as ConfigValueIsInvalid;
use Anthropic\Laravel\ClientBuilder;
use Anthropic\Laravel\Events\RequestSending;
use Anthropic\Laravel\Events\UsageRecorded;
use Anthropic\Laravel\Exceptions\BudgetExceeded;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Models\ListResponse;
use Anthropic\Testing\Responses\Fixtures\Messages\CreateResponseFixture;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class);

dataset('modes', ['whole' => [false], 'streamed' => [true]]);

/**
 * The docs' paused response, or the one that ends its turn, as the API answers a whole or a streamed request. Each used
 * 10 tokens in and 20 out, and one that resumes sends the cut text again from its start.
 */
function resumableAnswer(bool $streamed, ?string $token, bool $resuming = true, int $cached = 0): Closure
{
    // composed: the resumption page's paused response with a model and a usage, and the text it stops inside made whole
    $text = $token === null ? 'An index speeds up' : 'An ind';
    $details = $token === null ? ['type' => 'end_turn'] : ['type' => 'max_tokens', 'resumption' => ['type' => 'available', 'token' => $token]];
    $message = [
        'id' => 'msg_01XFDUDYJgAACzvnptvVoYEL', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6',
        'content' => $token === null ? [['type' => 'text', 'text' => $text]] : [],
        'incomplete_content' => $token === null ? [] : [['type' => 'incomplete_text', 'text' => $text, 'citations' => null]],
        'stop_reason' => $details['type'], 'stop_sequence' => null, 'stop_details' => $details,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 20, ...($cached > 0 ? ['cache_read_input_tokens' => $cached] : [])],
    ];

    if (! $streamed) {
        return fn () => Http::response($message);
    }

    $events = [
        ['type' => 'message_start', 'message' => [...$message, 'content' => [], 'incomplete_content' => [], 'stop_reason' => null, 'stop_details' => null, 'usage' => [...$message['usage'], 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'replayed' => $resuming, 'delta' => ['type' => 'text_delta', 'text' => 'An ind']],
        ...($token === null ? [['type' => 'content_block_delta', 'index' => 0, 'replayed' => false, 'delta' => ['type' => 'text_delta', 'text' => 'ex speeds up']]] : []),
        ['type' => 'content_block_stop', 'index' => 0, 'incomplete' => $token !== null],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $details['type'], 'stop_sequence' => null, 'stop_details' => $details], 'usage' => ['output_tokens' => 20]],
        ['type' => 'message_stop'],
    ];

    return fn () => Http::response(implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
}

/**
 * A client whose requests are answered with a paused response for each token, then the one that ends the turn.
 */
function answerPaused(bool $streamed, string|int ...$tokens): void
{
    $cached = $tokens['cached'] ?? 0;
    unset($tokens['cached']);
    $answers = [...array_map(fn (string $token, int $index): Closure => resumableAnswer($streamed, $token, $index > 0, $cached), $tokens, array_keys($tokens)), resumableAnswer($streamed, null, cached: $cached)];

    Http::fake(['*' => function () use (&$answers) {
        return (array_shift($answers) ?? throw new LogicException('No answer left.'))();
    }]);
}

function resumableReply(bool $streamed): CreateResponse
{
    $request = ['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.']]];

    return $streamed ? Anthropic::messages()->createStreamed($request)->finalMessage() : Anthropic::messages()->create($request);
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test', 'anthropic.http.laravel_client' => true]);
});

test('max_resumes finishes a turn that stopped early, each request an event of its own', function (bool $streamed) {
    config(['anthropic.max_resumes' => '3']);
    answerPaused($streamed, 'token-1');
    $sent = [];
    Event::listen(function (RequestSending $event) use (&$sent): void {
        $sent[] = $event->body['resumption'];
    });

    $reply = resumableReply($streamed);

    expect($reply->content[0]->text)->toBe('An index speeds up')
        ->and($reply->stop_reason)->toBe('end_turn')
        ->and($reply->usage->billedTokens())->toBe(60)
        ->and($sent)->toBe([['type' => 'enabled'], ['type' => 'enabled', 'token' => 'token-1']]);
})->with('modes');

test('it\'s off by default, and nothing is added to a request', function () {
    answerPaused(false, 'token-1');

    expect(resumableReply(false)->stop_reason)->toBe('max_tokens');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('anthropic-beta') && ! array_key_exists('resumption', $request->data()));
});

test('the usage of a resumed stream is recorded once, for every request', function () {
    config(['anthropic.max_resumes' => 3]);
    answerPaused(true, 'token-1', 'token-2');
    $recorded = [];
    Event::listen(function (UsageRecorded $event) use (&$recorded): void {
        $recorded[] = array_sum(array_column($event->usage['iterations'], 'output_tokens'));
    });

    resumableReply(true);

    expect($recorded)->toBe([60]);
});

test('an enforced budget that\'s used up stops the resuming, and never costs the reply', function (bool $streamed, int $tokens, int $requests) {
    config(['anthropic.max_resumes' => 5]);
    answerPaused($streamed, 'token-1', 'token-2', 'token-3');
    $budget = Anthropic::budget('user:7')->perDay($tokens);
    $budget->clear();
    $budget->enforce();

    $reply = resumableReply($streamed);

    expect($reply->incomplete_content[0]->text)->toBe('An ind')
        ->and($reply->resumptionToken())->toBe("token-{$requests}")
        ->and($budget->remaining())->toBe(max(0, $tokens - 30 * $requests));

    Http::assertSentCount($requests);
})->with('modes')->with([
    'after the first request' => [30, 1],
    'partway' => [50, 2],
]);

test('a budget that counts rate tokens beside a billed one is held to its own count, cache reads apart', function (bool $streamed, int $billed, int $rate, int $requests) {
    config(['anthropic.max_resumes' => 5]);
    // each request bills 130 tokens, 100 of them cache reads, which rate limits leave out
    answerPaused($streamed, 'token-1', 'token-2', 'token-3', cached: 100);
    Anthropic::budget('user:7')->perDay($billed)->clear();
    Anthropic::budget('model:opus')->perMinute($rate)->clear();
    Anthropic::budget('user:7')->perDay($billed)->enforce();
    Anthropic::budget('model:opus')->perMinute($rate)->counting('rate')->enforce();

    resumableReply($streamed);

    Http::assertSentCount($requests);
    expect(Anthropic::budget('user:7')->perDay($billed)->remaining())->toBe(max(0, $billed - 130 * $requests))
        ->and(Anthropic::budget('model:opus')->perMinute($rate)->remaining())->toBe(max(0, $rate - 30 * $requests));
})->with('modes')->with([
    'the billed one runs out' => [260, 1000, 2],
    'the rate one runs out' => [10000, 90, 3],
]);

test('a budget store that fails while a turn is paused gives the reply back, reported', function (bool $streamed) {
    config(['anthropic.max_resumes' => 5]);
    Exceptions::fake();
    $answer = resumableAnswer($streamed, 'token-1', false);
    Http::fake(['*' => function () use ($answer) {
        RateLimiter::partialMock()->shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('Connection refused'));

        return $answer();
    }]);
    Anthropic::budget('user:7')->perDay(1000)->clear();
    Anthropic::budget('user:7')->perDay(1000)->enforce();

    expect(resumableReply($streamed)->resumptionToken())->toBe('token-1');

    Http::assertSentCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Connection refused');
})->with('modes');

test('a retry of a resuming request goes out though the budget ran out while it waited', function (bool $streamed) {
    config(['anthropic.max_resumes' => 5, 'anthropic.max_retries' => 1]);
    $answers = [
        resumableAnswer($streamed, 'token-1', false),
        function () {
            // another worker's call takes the rest
            Anthropic::budget('user:7')->perDay(1000)->charge(5000);

            return Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529, ['retry-after-ms' => '1']);
        },
        resumableAnswer($streamed, null),
    ];
    Http::fake(['*' => function () use (&$answers) {
        return array_shift($answers)();
    }]);
    Anthropic::budget('user:7')->perDay(1000)->clear();
    Anthropic::budget('user:7')->perDay(1000)->enforce();

    expect(resumableReply($streamed)->content[0]->text)->toBe('An index speeds up');

    // a turn of its own is still refused, one that carries a token by hand too
    expect(fn () => Anthropic::messages()->create(['model' => 'claude-opus-5-6', 'max_tokens' => 1, 'messages' => [], 'resumption' => ['type' => 'enabled', 'token' => 'token-9']]))->toThrow(BudgetExceeded::class);
    Http::assertSentCount(3);
})->with('modes');

test('max_resumes and fallback_models on one connection are named as the mistake they are', function () {
    config(['anthropic.max_resumes' => 2, 'anthropic.fallback_models' => ['claude-opus-4-8']]);

    expect(fn () => Anthropic::messages())->toThrow(InvalidArgumentException::class, 'has both max_resumes and fallback_models');

    // a connection of its own turns either off
    config(['anthropic.connections.reports' => ['max_resumes' => 0], 'anthropic.connections.guides' => ['fallback_models' => []]]);
    Http::fake(['*' => Http::response(CreateResponseFixture::ATTRIBUTES)]);

    expect(Anthropic::connection('reports')->messages()->create(['model' => 'claude-opus-5-6', 'max_tokens' => 1, 'messages' => []]))->toBeInstanceOf(CreateResponse::class)
        ->and(Anthropic::connection('guides')->messages()->create(['model' => 'claude-opus-5-6', 'max_tokens' => 1, 'messages' => []]))->toBeInstanceOf(CreateResponse::class);
});

test('the limit is read as the client reads it', function (mixed $value, int $resumes) {
    expect(ClientBuilder::maxResumes(['max_resumes' => $value]))->toBe($resumes);
})->with([[null, 0], ['', 0], [0, 0], ['0', 0], ['3', 3], [2, 2], [' 4 ', 4], ['many', 0], [-1, 0]]);

test('a limit that isn\'t a whole number throws', function () {
    config(['anthropic.max_resumes' => 'many']);

    Anthropic::messages();
})->throws(ConfigValueIsInvalid::class, '[max_resumes]');

test('every resuming request counts toward the longest call', function () {
    config(['anthropic.request_timeout' => 50, 'anthropic.max_resumes' => 2]);
    Http::fake(['api.anthropic.com/*' => Http::response(ListResponse::fake()->toArray())]);

    $this->artisan('anthropic:doctor')
        ->expectsOutputToContain('150s (3 requests of 50s)')
        ->assertSuccessful();
});

test('a thread\'s turn is finished by itself too, held to the enforced budgets, and can go on by hand after them', function (bool $streamed) {
    config(['anthropic.max_resumes' => 5]);
    answerPaused($streamed, 'token-1', 'token-2');
    $budget = Anthropic::budget('user:7')->perDay(50);
    $budget->clear();
    $budget->enforce();
    $thread = Anthropic::messages()->thread(['model' => 'claude-opus-5-6', 'max_tokens' => 1024]);
    $turn = fn (?array $message): CreateResponse => $streamed ? $thread->sendStream($message)->finalMessage() : $thread->send($message);

    // the second request took the last of it, so the reply so far comes back rather than an exception
    expect($turn(['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'])->resumptionToken())->toBe('token-2')
        ->and($thread->isPaused())->toBeTrue()
        ->and(fn () => $turn(null))->toThrow(BudgetExceeded::class)
        ->and($thread->isPaused())->toBeTrue();

    $budget->clear();
    expect($turn(null)->content[0]->text)->toBe('An index speeds up')
        ->and($thread->isPaused())->toBeFalse();

    $sent = Http::recorded()->map(fn (array $pair): array => [$pair[0]->data()['thread']['type'], $pair[0]->data()['resumption']['token'] ?? null, count($pair[0]->data()['messages'])])->all();
    expect($sent)->toBe([['create', null, 1], ['continue', 'token-1', 0], ['continue', 'token-2', 0]]);
})->with('modes');

test('a tool runner finishes each turn by itself', function () {
    config(['anthropic.max_resumes' => 5]);
    answerPaused(false, 'token-1');

    $reply = Anthropic::messages()->toolRunner(['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Write it.']]])->runUntilDone();

    expect($reply->content[0]->text)->toBe('An index speeds up');
    Http::assertSentCount(2);
});
