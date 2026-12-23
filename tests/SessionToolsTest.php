<?php

declare(strict_types=1);

use Anthropic\Contracts\ClientContract;
use Anthropic\Contracts\Resources\SessionEventsContract;
use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Connection;
use Anthropic\Laravel\Events\SessionCallWaiting;
use Anthropic\Laravel\Events\SessionToolsEnded;
use Anthropic\Laravel\Events\ToolCalled;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Resources\SessionEvents as LaravelSessionEvents;
use Anthropic\Laravel\Sessions\CallsInCache;
use Anthropic\Laravel\Sessions\RunSessionTools;
use Anthropic\Resources\SessionEvents;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Tools\Sessions\SessionToolCall;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

afterEach(fn () => Facade::clearResolvedInstances());

class OrderBook
{
    /** @var list<string> */
    public array $asked = [];

    public function find(string $number): string
    {
        $this->asked[] = $number;

        return "Order {$number} has shipped.";
    }
}

/**
 * Finds an order by its number.
 */
class FindSessionOrder
{
    public static ?Closure $started = null;

    public function __construct(private OrderBook $orders) {}

    public function __invoke(string $number, ToolCall $call): string|ToolRunning
    {
        self::$started === null || (self::$started)();

        if ($number === 'down') {
            throw new RuntimeException('The order service is down.');
        }

        if ($number === 'slow') {
            usleep(1_100_000);
        }

        return $number === 'export' ? new ToolRunning('Started.') : $this->orders->find($number).($call->sessionId === 'sesn_1' ? '' : ' Whose?');
    }
}

class RunHeldSession extends RunSessionTools
{
    public static bool $held = false;

    public function middleware(): array
    {
        return [function (RunSessionTools $job, Closure $next): void {
            self::$held ? $job->release(3) : $next($job);
        }];
    }
}

class ApproveSmallRefunds
{
    public function __invoke(SessionEvent $call, string $sessionId): mixed
    {
        return match ($call->input['number'] ?? null) {
            'small' => true,
            'large' => "Not in {$sessionId}.",
            default => 'later' === ($call->input['number'] ?? null) ? 1 : null,
        };
    }
}

class RunCustomerSession extends RunSessionTools
{
    public int $every = 40;

    public function __construct(public string $customer)
    {
        parent::__construct('sesn_1');
    }

    public function tools(): array
    {
        return [Anthropic::tool(fn (string $number): string => "{$this->customer}: {$number}", name: 'find_session_order', description: 'Finds an order.')];
    }

    public function client(AnthropicManager $manager): Connection
    {
        return $manager->withApiKey('sk-ant-tenant');
    }
}

class AfterTheSession implements ShouldQueue
{
    use Queueable;

    public function handle(OrderBook $orders): void
    {
        $orders->asked[] = 'after';
    }
}

/**
 * A session over HTTP whose history the test writes: `events`, `status`, what was `sent`, and `next`, called with each event sent.
 */
function httpSession(): stdClass
{
    config(['anthropic.api_key' => 'sk-ant-test', 'anthropic.http.laravel_client' => true, 'anthropic.max_retries' => 0]);
    app()->instance(OrderBook::class, new OrderBook);
    $session = (object) ['status' => 'idle', 'events' => [], 'sent' => [], 'next' => null, 'answers' => []];
    Http::fake(function ($request) use ($session) {
        $answer = array_shift($session->answers);

        if ($answer !== null) {
            return $answer;
        }

        if ($request->method() === 'GET') {
            return Http::response(str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/events')
                ? ['data' => $session->events]
                : [...SessionResponse::fake()->toArray(), 'id' => 'sesn_1', 'status' => $session->status]);
        }

        $event = $request->data()['events'][0];
        $session->sent[] = $event;
        $session->events[] = ['id' => 'sevt_sent_'.count($session->sent), 'processed_at' => '2026-03-15T10:00:00Z', ...$event];
        $session->next === null || ($session->next)($event);

        return Http::response(['data' => [end($session->events)]]);
    });

    return $session;
}

/**
 * The agent calls the tool, and goes idle for it.
 */
function sessionCalls(stdClass $session, string $id, string $number, string $permission = 'allow', string $name = 'find_session_order'): void
{
    $session->events[] = ['type' => 'agent.custom_tool_use', 'id' => $id, 'name' => $name, 'input' => ['number' => $number], 'evaluated_permission' => $permission, 'processed_at' => '2026-03-15T10:00:00Z'];
    sessionGoesIdle($session, 'requires_action', [$id]);
}

function sessionGoesIdle(stdClass $session, string $reason = 'end_turn', array $calls = []): void
{
    $session->status = 'idle';
    $session->events[] = ['type' => 'session.status_idle', 'id' => 'sevt_idle_'.count($session->events), 'processed_at' => '2026-03-15T10:00:00Z', 'stop_reason' => ['type' => $reason, ...($calls === [] ? [] : ['event_ids' => $calls])]];
}

function sessionRuns(stdClass $session): void
{
    $session->status = 'running';
    $session->events[] = ['type' => 'session.status_running', 'id' => 'sevt_running_'.count($session->events), 'processed_at' => '2026-03-15T10:00:00Z'];
}

function databaseQueue(): void
{
    config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90], 'database.default' => 'testing']);
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        // Laravel 12's column
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
}

/**
 * Runs the next job, once its delay has passed; how long that was, or null without a job.
 */
function workOnce(): ?int
{
    $next = DB::table('jobs')->min('available_at');

    if ($next === null) {
        return null;
    }

    $delay = max(0, $next - now()->getTimestamp());
    test()->travel($delay)->seconds();
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    return $delay;
}

/**
 * The job in a row of the jobs table.
 */
function queuedJob(object $row): RunSessionTools
{
    return unserialize(json_decode($row->payload, true)['data']['command']);
}

test('a session\'s tools go by class name, with their events, and run once whichever process looks', function () {
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234');
    sessionCalls($session, 'sevt_2', 'down');
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): void {
        $reported[] = $exception->getMessage();
    });
    Event::fake([ToolCalled::class]);
    $outcomes = fn (array $calls): array => array_map(fn (SessionToolCall $call): string => "{$call->outcome} {$call->event->id}", $calls);

    expect($outcomes(Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class])->runWaiting()))->toBe(['answered sevt_1', 'answered sevt_2'])
        ->and(array_column($session->sent, 'content'))->toBe([[['type' => 'text', 'text' => 'Order 1234 has shipped.']], [['type' => 'text', 'text' => 'Error: The order service is down.']]])
        ->and($reported)->toBe(['The order service is down.'])
        ->and(Cache::get('anthropic:session-call:sevt_1'))->toBe(['state' => 'sent']);

    Event::assertDispatched(fn (ToolCalled $event): bool => [$event->connection, $event->name, $event->toolUseId, $event->input, $event->isError, $event->sessionId] === ['default', 'find_session_order', 'sevt_1', ['number' => '1234'], false, 'sesn_1']);
    Event::assertDispatched(fn (ToolCalled $event): bool => $event->toolUseId === 'sevt_2' && $event->isError);

    // another process, whose history doesn't show the results
    $session->events = array_values(array_filter($session->events, fn (array $event): bool => $event['type'] !== 'user.custom_tool_result'));

    expect(Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class])->runWaiting())->toBe([])
        ->and($session->sent)->toHaveCount(2);
});

test('the calls are kept in the store the config names', function () {
    $session = httpSession();
    config(['cache.stores.calls' => ['driver' => 'array'], 'anthropic.session_tools.store' => 'calls']);
    sessionCalls($session, 'sevt_1', '1234');
    Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class])->runWaiting();

    expect(Cache::store('calls')->get('anthropic:session-call:sevt_1'))->toBe(['state' => 'sent'])
        ->and(Cache::get('anthropic:session-call:sevt_1'))->toBeNull();
});

test('a store that takes no result is reported, and the result goes out', function () {
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234');
    $cache = Mockery::mock(Repository::class, ['add' => true, 'get' => null, 'put' => false]);
    $reported = 0;
    app(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): void {
        $reported += str_contains($exception->getMessage(), "didn't keep the state") ? 1 : 0;
    });
    Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class], record: new CallsInCache($cache))->runWaiting();

    expect($session->sent)->toHaveCount(1)->and($reported)->toBe(2);
});

test('a confirm class decides, and what isn\'t a yes, a no or a reason decides nothing', function () {
    $session = httpSession();
    foreach (['small', 'large', 'later', 'other'] as $i => $number) {
        sessionCalls($session, "sevt_{$i}", $number, 'ask');
    }
    $calls = Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class], ApproveSmallRefunds::class)->runWaiting();

    expect(array_map(fn (SessionToolCall $call): string => "{$call->outcome} {$call->event->id}", $calls))->toBe(['denied sevt_1', 'waiting sevt_2', 'waiting sevt_3', 'answered sevt_0'])
        ->and($session->sent[1])->toBe(['type' => 'user.tool_confirmation', 'tool_use_id' => 'sevt_1', 'result' => 'deny', 'deny_message' => 'Not in sesn_1.'])
        ->and(fn () => Anthropic::sessions()->events()->toolRunner('sesn_1', confirm: OrderBook::class))->toThrow(InvalidArgumentException::class, 'needs an __invoke() method')
        ->and(fn () => Anthropic::sessions()->events()->toolRunner('sesn_1', [['name' => 'find_session_order']]))->toThrow(InvalidArgumentException::class, 'takes tools it can run');
});

test('a fake\'s runner keeps nothing in the cache, and the resources pass on what they don\'t have', function () {
    config(['anthropic.connections.reports' => ['api_key' => 'sk-ant-reports']]);
    app()->instance(OrderBook::class, new OrderBook);
    $fake = Anthropic::fake()->respondTo([SessionEvents::class, 'list'], SessionEventListResponse::fake(['data' => [
        ['type' => 'agent.custom_tool_use', 'id' => 'sevt_1', 'name' => 'find_session_order', 'input' => ['number' => '1234'], 'evaluated_permission' => 'allow', 'processed_at' => '2026-03-15T10:00:00Z'],
        ['type' => 'session.status_idle', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:00Z', 'stop_reason' => ['type' => 'requires_action', 'event_ids' => ['sevt_1']]],
    ]]));

    expect(Anthropic::sessions()->events()->toolRunner('sesn_1', [FindSessionOrder::class])->runUntilDone())->toBe('requires_action')
        ->and(Cache::get('anthropic:session-call:sevt_1'))->toBeNull()
        ->and(Anthropic::connection('reports')->sessions()->events())->toBeInstanceOf(LaravelSessionEvents::class);

    Anthropic::sessions()->events()->finish('sesn_1', 'sevt_9', 'Done.');
    Anthropic::sessions()->events()->assertSentTimes(2, fn (string $method): bool => $method === 'send');
    Anthropic::sessions()->assertSent(fn (string $method): bool => $method === 'retrieve');
    $fake->assertNotSent(SessionEvents::class, fn (string $method): bool => $method === 'stream');

    // a client of the app's own, whose resource is neither
    $client = Mockery::mock(ClientContract::class);
    $sessions = Mockery::mock(SessionsContract::class);
    $sessions->shouldReceive('events')->andReturn(Mockery::mock(SessionEventsContract::class, ['iterate' => (fn () => yield from [])()]));
    $sessions->shouldReceive('retrieve')->andReturn(SessionResponse::fake(['status' => 'terminated']));
    $client->shouldReceive('sessions')->andReturn($sessions);

    expect((new Connection($client, 'own'))->sessions()->events()->toolRunner('sesn_1')->runUntilDone())->toBe('terminated');
});

test('the queued runner answers a session\'s calls look by look, without a sleep, and says when it ends', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234');
    $session->next = fn () => sessionRuns($session);
    $ended = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event;
    });

    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    $started = microtime(true);

    expect(workOnce())->toBe(0)
        ->and($session->sent)->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    $delays = [];
    // as the session stays quiet, it looks less often
    for ($i = 0; $i < 9; $i++) {
        $delays[] = workOnce();
    }

    expect($delays)->toBe([5, 5, 5, 7, 11, 16, 24, 30, 30]);

    sessionCalls($session, 'sevt_2', '5678');
    $session->next = fn () => sessionGoesIdle($session);

    expect(workOnce())->toBe(30)
        ->and(app(OrderBook::class)->asked)->toBe(['1234', '5678'])
        ->and($ended)->toBe([])
        // the same idle, seen twice, ends it
        ->and(workOnce())->toBe(5)
        ->and(workOnce())->toBeNull()
        ->and(array_map(fn (SessionToolsEnded $event): array => [$event->connection, $event->sessionId, $event->endedBy, $event->stopReason, $event->waiting], $ended))->toBe([['default', 'sesn_1', 'idle', 'end_turn', []]])
        ->and(Cache::get('anthropic:session-tools:sesn_1'))->toBeNull()
        ->and(microtime(true) - $started)->toBeLessThan(10);
});

test('a call that waits for a person is told once, however often the job is dispatched', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234', 'ask');
    sessionCalls($session, 'sevt_2', '1234', name: 'find_sesion_order');
    $waiting = $ended = [];
    Event::listen(function (SessionCallWaiting $event) use (&$waiting): void {
        $waiting[] = [$event->sessionId, $event->call['id'], $event->needsConfirmation];
    });
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = [$event->endedBy, array_column($event->waiting, 'id')];
    });

    for ($i = 0; $i < 2; $i++) {
        RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
        workOnce();
        workOnce();
    }

    expect(workOnce())->toBeNull()
        ->and($waiting)->toBe([['sesn_1', 'sevt_1', true], ['sesn_1', 'sevt_2', false]])
        ->and($ended)->toBe([['requires_action', ['sevt_1', 'sevt_2']], ['requires_action', ['sevt_1', 'sevt_2']]]);

    // the person's yes, and the job again
    $session->events[] = ['type' => 'user.tool_confirmation', 'id' => 'sevt_yes', 'tool_use_id' => 'sevt_1', 'result' => 'allow', 'processed_at' => null];
    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    workOnce();

    expect(app(OrderBook::class)->asked)->toBe(['1234']);
});

test('the newest dispatch takes a session over, and the job before it ends quietly', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $ended = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });

    RunSessionTools::dispatch('sesn_1');
    workOnce();
    $older = DB::table('jobs')->sole();
    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    workOnce();

    expect(DB::table('jobs')->count())->toBe(2);

    // the older one's next look finds another in charge
    $this->travel(5)->seconds();
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

    $left = DB::table('jobs')->sole();

    expect($left->id)->not->toBe($older->id)
        ->and(queuedJob($left)->tools())->toBe([FindSessionOrder::class])
        ->and($ended)->toBe([]);

    // a burst ends in one chain too
    for ($i = 0; $i < 5; $i++) {
        RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    }
    for ($i = 0; $i < 14; $i++) {
        workOnce();
    }

    expect(DB::table('jobs')->count())->toBe(1);
});

test('a job whose worker died after it queued the next look is redelivered and does nothing', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    RunSessionTools::dispatch('sesn_1');
    $dead = (array) DB::table('jobs')->sole();
    workOnce();
    // the next look runs, then the queue gives the first one back
    workOnce();
    DB::table('jobs')->insert(['attempts' => 1, 'available_at' => 0] + $dead);
    $requests = Http::recorded()->count();
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    expect(Http::recorded()->count())->toBe($requests)
        ->and(DB::table('jobs')->count())->toBe(1);

    // one that died before it did anything goes on, whatever the worker's tries
    DB::table('jobs')->delete();
    Cache::flush();
    DB::table('jobs')->insert(['attempts' => 1, 'available_at' => 0] + $dead);
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    expect(Http::recorded()->count())->toBe($requests + 2)
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a failure that can pass is another look later, and a refusal fails the job', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $ended = $failed = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });
    Event::listen(function (JobFailed $event) use (&$failed): void {
        $failed[] = $event->exception->getMessage();
    });
    $error = fn (int $status, array $headers = []) => Http::response(['type' => 'error', 'error' => ['type' => 'x', 'message' => "Status {$status}"]], $status, $headers);
    $session->answers = [$error(429, ['retry-after' => '40']), $error(529), Http::failedConnection(), $error(429, ['retry-after' => '5000'])];

    RunSessionTools::dispatch('sesn_1');
    $delays = [workOnce(), workOnce(), workOnce(), workOnce(), workOnce()];

    // the last capped at the longest delay SQS takes
    expect($delays)->toBe([0, 40, 5, 5, 900])->and($failed)->toBe([]);

    $session->answers = [$error(401)];
    workOnce();

    expect($failed)->toBe(['Status 401'])
        ->and($ended)->toBe(['failed'])
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a bug in the app\'s own code is tried again, and fails the job at the third time', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234', 'ask');
    $ended = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });

    RunSessionTools::dispatch('sesn_1', [], OrderBook::class);

    expect([workOnce(), workOnce(), workOnce(), workOnce()])->toBe([0, 30, 30, null])
        ->and($ended)->toBe(['failed'])
        ->and($session->sent)->toBe([]);
});

test('it stops after the time it was given, counted from its first look', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $ended = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });
    $job = new RunSessionTools('sesn_1');
    $job->until = 60;
    dispatch($job)->delay(300);

    expect(workOnce())->toBe(300)->and($ended)->toBe([]);

    $passed = 0;
    while (($delay = workOnce()) !== null) {
        $passed += $delay;
    }

    expect($ended)->toBe(['timeout'])
        ->and($passed)->toBeGreaterThanOrEqual(60)
        ->and($passed)->toBeLessThan(90);
});

test('a go that takes long goes on in a job of its own at once', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', 'slow');
    sessionCalls($session, 'sevt_2', '5678');
    $job = new RunSessionTools('sesn_1', [FindSessionOrder::class]);
    $job->timeout = 2;
    dispatch($job);
    workOnce();

    expect($session->sent)->toHaveCount(1)
        ->and(workOnce())->toBe(0)
        ->and($session->sent)->toHaveCount(2);
});

test('a job with a chain or in a batch says that neither can wait for it', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $failed = $ended = [];
    Event::listen(function (JobFailed $event) use (&$failed): void {
        $failed[] = $event->exception->getMessage();
    });
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });
    $batched = new class('sesn_1') extends RunSessionTools
    {
        public ?string $batchId = null;
    };
    $batched->batchId = 'batch_1';

    RunSessionTools::withChain([new AfterTheSession])->dispatch('sesn_1');
    workOnce();
    $batched->withFakeQueueInteractions()->handle(app(AnthropicManager::class));

    expect($failed)->toHaveCount(1)
        ->and($failed[0])->toContain("a chain can't wait for it")
        ->and($batched->job->failedWith->getMessage())->toContain("a batch can't wait for it")
        // nobody else was at the session
        ->and($ended)->toBe(['failed'])
        ->and(app(OrderBook::class)->asked)->toBe([])
        ->and($session->sent)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);

    // a run that is at work goes on, and hears nothing of it
    RunSessionTools::dispatch('sesn_1');
    workOnce();
    RunSessionTools::withChain([new AfterTheSession])->dispatch('sesn_1');
    workOnce();
    workOnce();

    expect($failed)->toHaveCount(2)
        ->and($ended)->toBe(['failed'])
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a next look that can\'t be queued leaves the job itself for it', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): void {
        $reported[] = $exception->getMessage();
    });
    RunSessionTools::dispatch('sesn_1');
    Queue::createPayloadUsing(fn () => throw new RuntimeException('No queue.'));

    try {
        workOnce();
    } finally {
        Queue::createPayloadUsing(null);
    }

    $job = DB::table('jobs')->sole();

    expect($reported)->toBe(['No queue.'])
        ->and($job->attempts)->toBe(1)
        ->and($job->available_at)->toBe(now()->getTimestamp() + 5)
        ->and(workOnce())->toBe(5)
        ->and(DB::table('jobs')->sole()->attempts)->toBe(0);
});

test('an app\'s own job has tools of its own, and a tenant\'s key stays out of the queue', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234');
    $session->next = fn () => sessionRuns($session);
    RunCustomerSession::dispatch('Ada');
    workOnce();

    expect($session->sent[0]['content'][0]['text'])->toBe('Ada: 1234')
        ->and(DB::table('jobs')->sole()->payload)->not->toContain('sk-ant-tenant')
        ->and(queuedJob(DB::table('jobs')->sole())->customer)->toBe('Ada')
        ->and(workOnce())->toBe(40);

    Http::assertSent(fn ($request): bool => $request->hasHeader('x-api-key', 'sk-ant-tenant'));
    Http::assertNotSent(fn ($request): bool => $request->hasHeader('x-api-key', 'sk-ant-test'));
});

test('on the sync queue it runs to the end in one go, under a fake too', function () {
    config(['queue.default' => 'sync', 'anthropic.connections.reports' => ['api_key' => 'sk-ant-reports']]);
    app()->instance(OrderBook::class, new OrderBook);
    Anthropic::fake()->respondTo([SessionEvents::class, 'list'], SessionEventListResponse::fake(['data' => [
        ['type' => 'agent.custom_tool_use', 'id' => 'sevt_1', 'name' => 'find_session_order', 'input' => ['number' => '1234'], 'evaluated_permission' => 'allow', 'processed_at' => '2026-03-15T10:00:00Z'],
        ['type' => 'session.status_idle', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:00Z', 'stop_reason' => ['type' => 'requires_action', 'event_ids' => ['sevt_1']]],
    ]]));
    Event::fake([SessionToolsEnded::class]);

    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    RunSessionTools::dispatchSync('sesn_1', [FindSessionOrder::class], anthropicConnection: 'reports');

    Event::assertDispatchedTimes(SessionToolsEnded::class, 2);
    Event::assertDispatched(fn (SessionToolsEnded $event): bool => $event->connection === 'reports' && $event->endedBy === 'requires_action');
    Anthropic::assertSentTimes(SessionEvents::class, 2, fn (string $method, string $sessionId, array $parameters): bool => $method === 'send' && $parameters['events'][0]['content'][0]['text'] === 'Order 1234 has shipped.');
});

test('what a queue can\'t do is said', function () {
    $job = new RunSessionTools('sesn_1');
    httpSession();
    $job->job = Mockery::mock(Job::class, ['getQueue' => 'https://sqs.us-east-1.amazonaws.com/1/sessions.fifo', 'attempts' => 1]);
    $job->job->shouldReceive('fail')->once()->withArgs(fn (Throwable $exception): bool => str_contains($exception->getMessage(), 'A FIFO queue can\'t delay a job'));
    $job->handle(app(AnthropicManager::class));

    expect(fn () => new RunSessionTools('sesn_1', [new OrderBook]))->toThrow(InvalidArgumentException::class, 'goes by its class name')
        ->and($job->tags())->toBe(['anthropic', 'anthropic:session:sesn_1']);
});

test('it stops at its time even when no request gets through', function () {
    databaseQueue();
    $session = httpSession();
    $session->answers = array_fill(0, 40, Http::failedConnection());
    $ended = [];
    Event::listen(function (SessionToolsEnded $event) use (&$ended): void {
        $ended[] = $event->endedBy;
    });
    $job = new RunSessionTools('sesn_1');
    $job->until = 60;
    dispatch($job);
    $passed = 0;
    while (($delay = workOnce()) !== null) {
        $passed += $delay;
    }

    expect($ended)->toBe(['timeout'])->and($passed)->toBe(60);
});

test('the last look tells who waits before it says that the time is up', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $heard = [];
    Event::listen(function (SessionCallWaiting $event) use (&$heard): void {
        $heard[] = $event->call['id'];
    });
    Event::listen(function (SessionToolsEnded $event) use (&$heard): void {
        $heard[] = $event->endedBy;
    });
    $job = new RunSessionTools('sesn_1');
    $job->until = 5;
    dispatch($job);
    workOnce();
    sessionCalls($session, 'sevt_1', '1', 'ask');
    $session->status = 'running';
    workOnce();

    expect($heard)->toBe(['sevt_1', 'timeout'])->and(DB::table('jobs')->count())->toBe(0);
});

test('an error of the API inside the app\'s own code is tried again as any other', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234', 'ask');
    app()->bind(ApproveSmallRefunds::class, fn () => new class
    {
        public static int $asked = 0;

        public function __invoke(): bool
        {
            return ++self::$asked > 1 ?: throw OverloadedException::fake();
        }
    });
    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class], ApproveSmallRefunds::class);
    workOnce();
    workOnce();

    expect(app(OrderBook::class)->asked)->toBe(['1234']);
});

test('a listener that always throws hears of a call three times, and each look leaves no key behind', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    sessionCalls($session, 'sevt_1', '1', 'ask');
    $session->status = 'running';
    $told = 0;
    Event::listen(function (SessionCallWaiting $event) use (&$told): void {
        $told++;
    });
    Event::listen(fn (SessionCallWaiting $event) => throw new RuntimeException('Down.'));
    config(['cache.stores.calls' => ['driver' => 'array', 'serialize' => false], 'anthropic.session_tools.store' => 'calls']);
    RunSessionTools::dispatch('sesn_1');

    for ($i = 0; $i < 20; $i++) {
        workOnce();
    }

    $keys = array_keys((fn (): array => $this->storage)->call(Cache::store('calls')->getStore()));

    expect($told)->toBe(3)
        // the claim, and the mark of the one dispatch
        ->and(count(preg_grep('/^anthropic:session-tools:/', $keys)))->toBe(2);
});

test('a listener that throws loses no waiting call, and none is told twice for it', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    sessionCalls($session, 'sevt_1', '1', 'ask');
    sessionCalls($session, 'sevt_2', '2', 'ask');
    $session->status = 'running';
    $told = [];
    Event::listen(function (SessionCallWaiting $event) use (&$told): void {
        $told[] = $event->call['id'];

        if ($told === ['sevt_1']) {
            throw new RuntimeException('The chat is down.');
        }
    });

    RunSessionTools::dispatch('sesn_1');
    workOnce();

    // the one that failed comes again with the next look, which was queued before
    expect($told)->toBe(['sevt_1', 'sevt_2']);

    // the job it threw in comes back too, and finds another in charge
    for ($i = 0; $i < 8; $i++) {
        workOnce();
    }

    expect($told)->toBe(['sevt_1', 'sevt_2', 'sevt_1'])
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a call is told again when it waits for its tool and no longer for a person', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1', 'ask', 'find_sesion_order');
    $told = [];
    Event::listen(function (SessionCallWaiting $event) use (&$told): void {
        $told[] = $event->needsConfirmation;
    });
    $look = function (): void {
        RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
        while (workOnce() !== null) {
        }
    };
    $look();
    $session->events[] = ['type' => 'user.tool_confirmation', 'id' => 'sevt_yes', 'tool_use_id' => 'sevt_1', 'result' => 'allow', 'processed_at' => '2026-03-15T10:00:00Z'];
    $look();
    $look();

    expect($told)->toBe([true, false]);
});

test('a new dispatch takes over though a middleware sent it back before it ran', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    RunSessionTools::dispatch('sesn_1');
    workOnce();
    RunHeldSession::$held = true;
    RunHeldSession::dispatch('sesn_1', [FindSessionOrder::class]);
    workOnce();
    RunHeldSession::$held = false;
    sessionCalls($session, 'sevt_1', '1234');

    for ($i = 0; $i < 6; $i++) {
        workOnce();
    }

    expect(app(OrderBook::class)->asked)->toBe(['1234']);
});

test('a ToolCalled listener that throws is reported, and every result goes out', function () {
    databaseQueue();
    $session = httpSession();
    foreach (['1', '2', '3', '4'] as $number) {
        sessionCalls($session, "sevt_{$number}", $number);
    }
    $reported = 0;
    app(ExceptionHandler::class)->reportable(function (LogicException $exception) use (&$reported): void {
        $reported++;
    });
    Event::listen(fn (ToolCalled $event) => throw new LogicException('No.'));
    RunSessionTools::dispatch('sesn_1', [FindSessionOrder::class]);
    workOnce();

    expect($session->sent)->toHaveCount(4)->and($reported)->toBe(4);
});

test('a worker never sleeps through the client\'s own retries', function () {
    databaseQueue();
    $session = httpSession();
    config(['anthropic.max_retries' => 3]);
    sessionRuns($session);
    $session->answers = [Http::response(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Slow down']], 429, ['retry-after' => '20'])];
    $started = microtime(true);
    RunSessionTools::dispatch('sesn_1');

    expect([workOnce(), workOnce()])->toBe([0, 20])
        ->and(microtime(true) - $started)->toBeLessThan(5);
});

test('answers nobody can read are waited out once the session was read', function () {
    databaseQueue();
    $session = httpSession();
    sessionRuns($session);
    $page = fn () => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']);
    RunSessionTools::dispatch('sesn_1');
    workOnce();
    $session->answers = [$page(), $page(), $page(), $page()];

    expect([workOnce(), workOnce(), workOnce(), workOnce(), workOnce()])->toBe([5, 5, 5, 5, 5])
        ->and(DB::table('jobs')->count())->toBe(1);
});

test('a job\'s own settings are read as Laravel reads them', function () {
    databaseQueue();
    $session = httpSession();
    sessionCalls($session, 'sevt_1', '1234');
    $job = new RunSessionTools('sesn_1', [FindSessionOrder::class]);
    // no limit, to Laravel
    $job->timeout = 0;
    $job->every = 0;
    $lostAfter = null;
    Event::listen(function (ToolCalled $event) use (&$lostAfter): void {
        $lostAfter = Cache::get('anthropic:session-call:sevt_1')['lost_at'] ?? $lostAfter;
    });
    FindSessionOrder::$started = function () use (&$lostAfter): void {
        $lostAfter = Cache::get('anthropic:session-call:sevt_1')['lost_at'] - time();
    };
    Queue::push($job, '', 'sessions');
    $row = DB::table('jobs')->sole();
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'sessions']);
    FindSessionOrder::$started = null;

    expect($row->queue)->toBe('sessions')
        ->and($lostAfter)->toBeGreaterThan(890)
        // the next look goes where a worker found this one, and never at once
        ->and(DB::table('jobs')->sole()->queue)->toBe('sessions')
        ->and(DB::table('jobs')->sole()->available_at)->toBe(now()->getTimestamp() + 1);
});

test('a job that failed names the connection its session belongs to', function () {
    httpSession();
    config(['anthropic.connections.reports' => ['api_key' => 'sk-ant-reports']]);
    Event::fake([SessionToolsEnded::class]);
    $job = new class('sesn_1') extends RunSessionTools
    {
        public function client(AnthropicManager $manager): Connection
        {
            return $manager->connection('reports');
        }
    };
    $job->failed(new RuntimeException('No.'));

    Event::assertDispatched(fn (SessionToolsEnded $event): bool => [$event->connection, $event->endedBy, $event->waiting] === ['reports', 'failed', []]);
});

test('the job can be unserialized into a subclass on every PHP version', function () {
    $broken = [];

    foreach ((new ReflectionClass(RunSessionTools::class))->getProperties() as $property) {
        // a parent's readonly property can't be set from a subclass before PHP 8.4, and a private one isn't in the payload
        if ($property->isReadOnly() || $property->isPrivate()) {
            $broken[] = $property->getName();
        }
    }

    expect($broken)->toBe([])
        ->and(unserialize(serialize(new RunCustomerSession('Ada')))->sessionId)->toBe('sesn_1');
});
