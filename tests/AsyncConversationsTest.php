<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Laravel\Conversations\Conversation;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\ServiceProvider;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\BaseToolRunner;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The async tools guide's slow tool, its work in a queued job.
 */
class RunTestSuite
{
    public static ?Conversation $conversation = null;

    public static ?Closure $dispatch = null;

    public function __invoke(string $package, ToolCall $call): ToolRunning
    {
        if (self::$dispatch instanceof Closure) {
            (self::$dispatch)($call->id);
        }

        return new ToolRunning("Started the tests of {$package}. They are still running.");
    }
}

/**
 * A wait tool with a cache breakpoint of its own.
 */
class CachedWaitTool extends WaitTool
{
    public function toArray(): array
    {
        return [...parent::toArray(), 'cache_control' => ['type' => 'ephemeral']];
    }
}

/**
 * The docs' job, on whatever queue.
 */
class RunTestSuiteJob implements ShouldQueue
{
    use Dispatchable;

    /** @var list<CreateResponse|null> */
    public static array $replies = [];

    public function __construct(public int $conversationId, public string $toolUseId) {}

    public function handle(): void
    {
        $conversation = Conversation::query()->findOrFail($this->conversationId);
        $conversation->finish($this->toolUseId, '227 passed, 1 failed: test_login');
        self::$replies[] = $conversation->continueRun([RunTestSuite::class, WaitTool::class]);
    }
}

function testsRunReply(string $id = 'msg_1', string $call = 'toolu_1'): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [Blocks::toolUse('run_test_suite', ['package' => 'api'], $call)], 'stop_reason' => 'tool_use']);
}

function waitReply(string $id = 'msg_2', string $call = 'toolu_wait'): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [Blocks::text('The tests are running.'), Blocks::toolUse('wait', [], $call)], 'stop_reason' => 'tool_use']);
}

function saidReply(string $id, string $text = 'test_login failed.', string $stop = 'end_turn'): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [Blocks::text($text)], 'stop_reason' => $stop]);
}

function asyncResult(string $id, string $content, ?string $status = null): array
{
    return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $content, ...($status === null ? [] : ['status' => $status])];
}

function asyncConversation(string $mode = Conversation::REPLAY): Conversation
{
    return Conversation::start(['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'tools' => [Anthropic::tool(RunTestSuite::class), new WaitTool]], mode: $mode);
}

/**
 * A conversation whose run ended while its tests go on.
 *
 * @param  list<mixed>  $then  the replies after the run's
 */
function testingConversation(array $then = [], string $mode = Conversation::REPLAY): Conversation
{
    Anthropic::fake([testsRunReply(), waitReply(), ...$then]);
    $conversation = asyncConversation($mode);
    $conversation->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests of the api package.');

    return Conversation::query()->findOrFail($conversation->id);
}

/**
 * The content of a request's last message.
 *
 * @return list<array<string, mixed>>|string
 */
function lastContent(int $request): array|string
{
    $messages = Anthropic::sent(Messages::class)[$request]->args()[0]['messages'];

    return end($messages)['content'];
}

function waitingRows(): int
{
    return DB::table('anthropic_conversation_results')->count();
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test', 'queue.default' => 'sync']);
    RunTestSuite::$dispatch = null;
    RunTestSuiteJob::$replies = [];
    (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
    (require __DIR__.'/../database/conversation-results/2026_12_23_000000_create_anthropic_conversation_results_table.php')->up();
});

dataset('modes of a conversation', [Conversation::REPLAY, Conversation::THREAD]);

test('a job gives a call its outcome, and continueRun() goes on with it', function (string $mode) {
    $conversation = testingConversation([saidReply('msg_3')], $mode);

    expect(array_column($conversation->runningCalls(), 'id'))->toBe(['toolu_1'])
        ->and($conversation->messages()->pluck('stop_reason')->last())->toBe('tool_use')
        // nothing has come: no request
        ->and($conversation->continueRun([RunTestSuite::class, WaitTool::class]))->toBeNull()
        ->and($conversation->turn)->toBe(1);

    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');
    expect($conversation->runningCalls())->toBe([])
        ->and(waitingRows())->toBe(1);

    $reply = Conversation::query()->findOrFail($conversation->id)->continueRun([RunTestSuite::class, WaitTool::class]);

    expect($reply->content[0]->text)->toBe('test_login failed.')
        ->and(lastContent(2))->toBe([asyncResult('toolu_wait', 'A result arrived.'), asyncResult('toolu_1', '227 passed, 1 failed: test_login')])
        ->and(waitingRows())->toBe(0)
        ->and($conversation->messages()->count())->toBe(6);

    // a queue that delivers twice sends nothing, and the row goes with the next turn that looks
    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');
    expect($conversation->continueRun([RunTestSuite::class, WaitTool::class]))->toBeNull();
    Anthropic::assertSentTimes(Messages::class, 3);
})->with('modes of a conversation');

test('on the sync queue the job runs inside the run, which takes its outcome after the next reply', function (string $mode) {
    Anthropic::fake([testsRunReply(), waitReply(), saidReply('msg_3')]);
    $conversation = asyncConversation($mode);
    RunTestSuite::$dispatch = fn (string $id) => RunTestSuiteJob::dispatch($conversation->id, $id);
    $started = microtime(true);
    $reply = $conversation->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests of the api package.');

    expect($reply->content[0]->text)->toBe('test_login failed.')
        ->and(RunTestSuiteJob::$replies)->toBe([null])
        ->and(microtime(true) - $started)->toBeLessThan(5.0)
        ->and(lastContent(1))->toBe([asyncResult('toolu_1', 'Started the tests of api. They are still running.', 'running')])
        ->and(lastContent(2)[1])->toBe(asyncResult('toolu_1', '227 passed, 1 failed: test_login'))
        ->and(waitingRows())->toBe(0);
})->with('modes of a conversation');

test('a job that ends while a run is under way carries it on, and its own continueRun() then sends nothing', function () {
    Anthropic::fake();
    $conversation = asyncConversation();
    $answers = [
        fn (): CreateResponse => testsRunReply(),
        function () use ($conversation): CreateResponse {
            // another process, while Claude answers
            Conversation::query()->findOrFail($conversation->id)->finish('toolu_1', '227 passed, 1 failed: test_login');

            return waitReply();
        },
        fn (): CreateResponse => saidReply('msg_3'),
    ];
    Anthropic::respondTo([Messages::class, 'create'], function () use (&$answers): CreateResponse {
        return array_shift($answers)();
    });

    expect($conversation->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests.')->content[0]->text)->toBe('test_login failed.')
        ->and(Conversation::query()->findOrFail($conversation->id)->continueRun([RunTestSuite::class, WaitTool::class]))->toBeNull()
        ->and(waitingRows())->toBe(0);
});

test('a message takes what has come, streamed or not, and a turn that fails leaves it waiting', function (bool $streamed) {
    $reply = saidReply('msg_3');
    $conversation = testingConversation([OverloadedException::fake(), $streamed ? CreateStreamedResponse::fake($reply) : $reply]);
    $conversation->progress('toolu_1', '120 of 228 done.');
    $conversation->finish('toolu_1', new ToolError('exit code 1'));
    $turn = fn () => $streamed ? $conversation->stream('How far is it?')->finalMessage() : $conversation->send('How far is it?');

    expect($turn)->toThrow(OverloadedException::class)
        ->and(waitingRows())->toBe(2);

    $turn();
    $messages = Anthropic::sent(Messages::class)[3]->args()[0]['messages'];

    expect(array_slice($messages, -2))->toBe([
        ['role' => 'user', 'content' => [asyncResult('toolu_wait', 'A result arrived.'), asyncResult('toolu_1', "120 of 228 done.\nexit code 1", 'failed')]],
        ['role' => 'user', 'content' => 'How far is it?'],
    ])
        ->and(waitingRows())->toBe(0);
})->with(['whole' => [false], 'streamed' => [true]]);

test('a result the API would refuse fails its job, not the conversation', function () {
    $conversation = testingConversation();

    expect(fn () => $conversation->finish('toolu_1', [['type' => 'tool_reference', 'tool_name' => 'x']]))->toThrow(InvalidArgumentException::class, 'tool_reference');
    $conversation->progress('toolu_1', '');

    expect(waitingRows())->toBe(0);
});

test('a run that fails after it took a result keeps it in the state it stores', function () {
    $conversation = testingConversation([testsRunReply('msg_3', 'toolu_2'), OverloadedException::fake(), saidReply('msg_4')]);
    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');

    expect(fn () => $conversation->continueRun([RunTestSuite::class, WaitTool::class]))->toThrow(OverloadedException::class)
        ->and(waitingRows())->toBe(0)
        ->and(array_column($conversation->runningCalls(), 'id'))->toBe(['toolu_2'])
        // the results it didn't get to send wait for it
        ->and(Conversation::query()->findOrFail($conversation->id)->continueRun([RunTestSuite::class, WaitTool::class])->content[0]->text)->toBe('test_login failed.')
        ->and(lastContent(4))->toBe([asyncResult('toolu_2', 'Started the tests of api. They are still running.', 'running')]);
});

test('a fork gets what waits for its calls, and leaves it to the conversation too', function () {
    $conversation = testingConversation([saidReply('msg_3'), saidReply('msg_4')]);
    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');
    $fork = $conversation->fork();

    expect($fork->runningCalls())->toBe([])
        ->and($fork->continueRun([RunTestSuite::class, WaitTool::class])->id)->toBe('msg_3')
        ->and(waitingRows())->toBe(1)
        ->and($conversation->continueRun([RunTestSuite::class, WaitTool::class])->id)->toBe('msg_4')
        ->and(waitingRows())->toBe(0);
});

test('a paused conversation, or one with a call nobody answered, isn\'t gone on with', function () {
    $paused = CreateResponse::fake(['id' => 'msg_3', 'content' => [Blocks::text('One moment.')], 'stop_reason' => 'max_tokens', 'stop_details' => ['type' => 'max_tokens', 'resumption' => ['type' => 'available', 'token' => 'token-1']]]);
    $conversation = testingConversation([$paused]);
    $conversation->send('How far is it?');
    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');

    expect($conversation->continueRun([RunTestSuite::class, WaitTool::class]))->toBeNull()
        // the thread's state has it from here
        ->and(waitingRows())->toBe(0)
        ->and(json_decode($conversation->state, true)['late']['toolu_1']['result']['content'])->toBe('227 passed, 1 failed: test_login');

    $conversation = testingConversation([testsRunReply('msg_3', 'toolu_2')]);
    $conversation->send('And run them again.');
    $conversation->finish('toolu_1', '227 passed, 1 failed: test_login');

    expect($conversation->continueRun([RunTestSuite::class, WaitTool::class]))->toBeNull();
    Anthropic::assertSentTimes(Messages::class, 3);
});

test('a refused run leaves the fields it was given for itself off the conversation', function () {
    $refusal = CreateResponse::fake(['id' => 'msg_3', 'content' => [], 'stop_reason' => 'refusal']);
    Anthropic::fake([testsRunReply(), saidReply('msg_2', 'Running.'), $refusal, saidReply('msg_4')]);
    $conversation = asyncConversation();
    $wait = new WaitTool(until: function (BaseToolRunner $runner) use ($conversation): void {
        // what a job stores while the run holds is there once until is done
        $conversation->finish('toolu_1', 'something refused');
    });

    expect($conversation->runTools([RunTestSuite::class, $wait], 'Run the tests.', ['temperature' => 0.5])->stop_reason)->toBe('refusal');

    $conversation->send('And now?');
    $request = Anthropic::sent(Messages::class)[3]->args()[0];

    expect($request)->not->toHaveKey('temperature')
        ->and($request['messages'][3]['content'][0]['text'])->toBe('Running.')
        ->and($request['messages'][4]['content'])->toBe([asyncResult('toolu_1', 'run_test_suite: This tool call has finished. Its output was withheld.')]);
});

test('an app without the results table keeps its conversations, tools and pruning', function () {
    Schema::drop('anthropic_conversation_results');
    config(['anthropic.conversations.prune_after_days' => 30]);
    Anthropic::fake([CreateResponse::fake(['content' => [Blocks::toolUse('get_time', [], 'toolu_1')], 'stop_reason' => 'tool_use']), saidReply('msg_2', 'It is noon.'), saidReply('msg_3', 'Yes.')]);
    $tool = Tool::make('get_time', fn (): string => '12:00');
    $conversation = Conversation::start(['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'tools' => [$tool]]);
    $conversation->runTools([$tool], 'What time is it?');
    $conversation->send('Sure?');
    $conversation->fork();

    expect($conversation->runningCalls())->toBe([])
        ->and($conversation->continueRun([$tool]))->toBeNull()
        ->and(fn () => $conversation->finish('toolu_1', 'late'))->toThrow(QueryException::class);

    $this->travel(31)->days();
    $this->artisan('model:prune', ['--model' => [Conversation::class]])->assertSuccessful();

    expect(Conversation::query()->count())->toBe(0);
});

test('the results\' migration is published with the conversations\', or alone, and its rows go with their conversation', function () {
    $paths = BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-conversation-results-migration');
    $conversation = testingConversation();
    $conversation->finish('toolu_1', 'done');
    config(['anthropic.conversations.prune_after_days' => 30]);
    $this->travel(31)->days();
    $this->artisan('model:prune', ['--model' => [Conversation::class]])->assertSuccessful();

    expect($paths)->toHaveCount(1)
        ->and(array_keys($paths)[0])->toEndWith('conversation-results')
        ->and(BaseServiceProvider::pathsToPublish(ServiceProvider::class, 'anthropic-conversation-migrations'))->toHaveCount(2)
        ->and(waitingRows())->toBe(0);

    (require __DIR__.'/../database/conversation-results/2026_12_23_000000_create_anthropic_conversation_results_table.php')->down();
    expect(Schema::hasTable('anthropic_conversation_results'))->toBeFalse();
});

test('running results an app sends itself need no table', function (string $mode) {
    Schema::drop('anthropic_conversation_results');
    Anthropic::fake([testsRunReply(), waitReply(), saidReply('msg_3')]);
    $conversation = asyncConversation($mode);
    $conversation->send('Run the tests.');
    $conversation->send([['role' => 'user', 'content' => [asyncResult('toolu_1', 'Started. They are still running.', 'running')]]]);
    $conversation->fork();
    $conversation->send([['role' => 'user', 'content' => [asyncResult('toolu_wait', 'A result arrived.'), asyncResult('toolu_1', 'All passed.')]]]);

    expect($conversation->runningCalls())->toBe([])
        ->and(lastContent(2))->toBe([asyncResult('toolu_wait', 'A result arrived.'), asyncResult('toolu_1', 'All passed.')]);
})->with('modes of a conversation');

test('runTools() without a message gives the last reply while a call still runs and nothing has come', function (string $mode, bool $holds) {
    $conversation = testingConversation(mode: $mode);
    $tool = $holds ? new WaitTool(until: fn (): null => null) : WaitTool::class;

    expect($conversation->runTools([RunTestSuite::class, $tool])->id)->toBe('msg_2')
        ->and($conversation->messages()->count())->toBe(4);
    Anthropic::assertSentTimes(Messages::class, 2);
})->with('modes of a conversation')->with(['ended' => [false], 'until gave up' => [true]]);

test('a run that sends nothing stores none of its tools, and one that may send nothing keeps no message', function (string $mode) {
    $conversation = testingConversation([saidReply('msg_3', 'Halfway.')], $mode);
    $reworded = Anthropic::tool(RunTestSuite::class, description: 'Run every test of one package.');

    expect($conversation->runTools([$reworded, WaitTool::class])->id)->toBe('msg_2')
        ->and(fn () => $conversation->runTools([RunTestSuite::class, WaitTool::class], 'Hello', maxIterations: 0))->toThrow(RuntimeException::class, 'ended without a reply')
        ->and($conversation->messages()->count())->toBe(4)
        ->and($conversation->send('How far is it?')->id)->toBe('msg_3');
})->with('modes of a conversation');

test('a result whose insert is a deadlock\'s victim is kept all the same', function () {
    $conversation = testingConversation();
    $failures = 1;
    DB::connection()->beforeExecuting(function (string $query) use (&$failures): void {
        if (str_contains($query, 'insert into "anthropic_conversation_results"') && $failures-- > 0) {
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });
    $conversation->finish('toolu_1', 'All passed.');

    expect(waitingRows())->toBe(1);
});

test('the results are kept on the conversation\'s own database, and read from its write connection', function () {
    config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'tenant_']]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('tenant');
    (require __DIR__.'/../database/conversations/2026_10_31_000000_create_anthropic_conversations_tables.php')->up();
    (require __DIR__.'/../database/conversation-results/2026_12_23_000000_create_anthropic_conversation_results_table.php')->up();
    DB::setDefaultConnection($default);
    Anthropic::fake([testsRunReply(), waitReply(), saidReply('msg_3')]);
    $conversation = Conversation::on('tenant')->make()->forceFill(['mode' => Conversation::REPLAY, 'turn' => 0, 'state' => asyncConversation()->state]);
    $conversation->save();
    $conversation->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests.');
    // a replica that has the table, but none of its rows yet
    $replica = new PDO('sqlite::memory:');
    $replica->exec('create table "tenant_anthropic_conversation_results" ("id" integer primary key, "conversation_id" integer, "tool_use_id" varchar, "result" text, "created_at" datetime)');
    DB::connection('tenant')->setReadPdo($replica);
    $conversation->finish('toolu_1', 'All passed.');

    expect(DB::connection('tenant')->table('anthropic_conversation_results')->useWritePdo()->count())->toBe(1)
        ->and(waitingRows())->toBe(0)
        ->and($conversation->runningCalls())->toBe([])
        ->and($conversation->continueRun([RunTestSuite::class, WaitTool::class])->id)->toBe('msg_3')
        ->and(DB::connection('tenant')->table('anthropic_conversation_results')->useWritePdo()->count())->toBe(0);
});

test('a run takes an update once, however often it looks', function () {
    Anthropic::fake();
    $conversation = asyncConversation();
    $answers = [
        fn (): CreateResponse => testsRunReply(),
        function () use ($conversation): CreateResponse {
            Conversation::query()->findOrFail($conversation->id)->progress('toolu_1', '120 of 228 done.');

            return testsRunReply('msg_2', 'toolu_2');
        },
        fn (): CreateResponse => testsRunReply('msg_3', 'toolu_3'),
        fn (): CreateResponse => saidReply('msg_4', 'Halfway.'),
    ];
    Anthropic::respondTo([Messages::class, 'create'], function () use (&$answers): CreateResponse {
        return array_shift($answers)();
    });
    $bound = [];
    DB::listen(function ($query) use (&$bound): void {
        if (str_starts_with($query->sql, 'select "id", "tool_use_id"')) {
            $bound[] = count($query->bindings);
        }
    });
    $conversation->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests.');

    // a database takes so many bound parameters: the rows it has already aren't among them
    expect(max($bound))->toBe(1)
        ->and(count($bound))->toBeGreaterThan(1)
        ->and(array_column(lastContent(2), 'content', 'tool_use_id')['toolu_1'])->toBe('120 of 228 done.')
        ->and(lastContent(3))->toBe([asyncResult('toolu_3', 'Started the tests of api. They are still running.', 'running')])
        ->and(waitingRows())->toBe(0);
});

test('until that throws leaves the conversation at the reply that waits', function () {
    Anthropic::fake([testsRunReply(), waitReply(), saidReply('msg_3')]);
    $conversation = asyncConversation();
    $wait = new WaitTool(until: fn () => throw new RuntimeException('The job store is down.'));

    expect(fn () => $conversation->runTools([RunTestSuite::class, $wait], 'Run the tests.'))->toThrow(RuntimeException::class, 'The job store is down.')
        ->and($conversation->messages()->pluck('response_id')->filter()->all())->toContain('msg_2');

    $conversation->finish('toolu_1', 'All passed.');
    $conversation->continueRun([RunTestSuite::class, WaitTool::class]);

    expect(lastContent(2)[0])->toBe(asyncResult('toolu_wait', 'A result arrived.'));
});

test('a run of one conversation doesn\'t keep another\'s results waiting', function () {
    $other = testingConversation();
    $other->finish('toolu_1', 'All passed.');
    Anthropic::fake([testsRunReply('msg_5', 'toolu_5'), saidReply('msg_6', 'All passed.'), saidReply('msg_7', 'Running.')]);
    RunTestSuite::$dispatch = function () use ($other): void {
        expect($other->continueRun([RunTestSuite::class, WaitTool::class])->id)->toBe('msg_6');
    };

    expect(asyncConversation()->runTools([RunTestSuite::class, WaitTool::class], 'Run the tests.')->id)->toBe('msg_7');
});

test('a wait tool of the app\'s own keeps its definition, and one the container builds holds the run too', function (string $mode) {
    Anthropic::fake([testsRunReply(), saidReply('msg_2', 'Running.'), saidReply('msg_3')]);
    $conversation = null;
    $this->app->bind(CachedWaitTool::class, function () use (&$conversation): CachedWaitTool {
        return new CachedWaitTool(until: fn () => $conversation->finish('toolu_1', 'All passed.'));
    });
    $conversation = Conversation::start(['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'tools' => [Anthropic::tool(RunTestSuite::class), new CachedWaitTool]], mode: $mode);

    expect($conversation->runTools([RunTestSuite::class, CachedWaitTool::class], 'Run the tests.')->id)->toBe('msg_3')
        ->and(Anthropic::sent(Messages::class)[0]->args()[0]['tools'][1])->toBe(['type' => 'wait_20261101', 'name' => 'wait', 'cache_control' => ['type' => 'ephemeral']])
        ->and(lastContent(2))->toBe([asyncResult('toolu_1', 'All passed.')]);
})->with('modes of a conversation');

test('an empty object in a result\'s blocks stays one', function () {
    $conversation = testingConversation([saidReply('msg_3')]);
    $conversation->finish('toolu_1', [['type' => 'search_result', 'source' => 'https://example.com', 'title' => 'Log', 'content' => [Blocks::text('All passed.')], 'citations' => new stdClass]]);
    $conversation->continueRun([RunTestSuite::class, WaitTool::class]);

    expect(json_encode(lastContent(2)))->toContain('"citations":{}');
});
