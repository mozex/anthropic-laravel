<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Sessions;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Connection;
use Anthropic\Laravel\Events\SessionCallWaiting;
use Anthropic\Laravel\Events\SessionToolsEnded;
use Anthropic\Laravel\Resources\SessionEvents;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Tools\Sessions\SessionFailure;
use Anthropic\Tools\Sessions\SessionToolCall;
use Anthropic\Tools\Sessions\SessionToolRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Answers the tool calls of a Managed Agents session from the queue, without holding a worker while the agent works: it runs
 * the calls that wait, then queues itself again to look a few seconds later, until the session is idle with nothing left to
 * answer. Dispatch it after each message you send the session, each decision on a call, and each `finish()`:
 * `RunSessionTools::dispatch($sessionId, [FindOrder::class])`. A newer dispatch for a session takes over from an older one.
 *
 * Extend it for tools that need to know whose session it is: a constructor of your own that calls this one, `tools()` with the
 * objects, `confirm()`, and `client()` for another connection or a tenant's key. It can't have a chain or be in a batch, which would
 * go on after the first look: listen for `SessionToolsEnded`.
 */
class RunSessionTools implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The seconds the job may run, which every tool call has to fit in; the worker's `--timeout` without it. Keep the queue
     * connection's `retry_after` above it.
     */
    public ?int $timeout = null;

    /**
     * The seconds before it looks at a working session again: this at first, and up to 30 as the session stays quiet.
     */
    public int $every = 5;

    /**
     * The seconds after its first look at which it stops for good, whatever the session does.
     */
    public int $until = 3600;

    /**
     * A worker's timeout counts as one, and the next try goes on where it left off.
     */
    public int $maxExceptions = 3;

    public int $backoff = 30;

    /**
     * What tells this look from any other at its session.
     */
    protected string $lookToken;

    /**
     * The look that queued this one.
     */
    protected ?string $lookParent = null;

    protected ?int $lookUntil = null;

    /**
     * What the looks before this one learned, and the seconds since.
     *
     * @var array{mark: string, quiet: int, told: list<string>, refused: list<string>}|null
     */
    protected ?array $lookState = null;

    protected int $lookDelay = 0;

    /**
     * No property here is readonly or private: PHP 8.2 and 8.3 can't unserialize a parent's readonly property into a subclass,
     * and `SerializesModels` leaves out a parent's private ones.
     *
     * @param  list<class-string>  $tools
     * @param  class-string|null  $confirm  an invokable class the container builds, asked for each call that needs a person's
     *                                      decision with the call and the session's ID; see `confirm()`
     * @param  string|null  $anthropicConnection  one of `anthropic.connections`; the default connection without it
     */
    public function __construct(
        public string $sessionId,
        protected array $tools = [],
        protected ?string $confirm = null,
        public ?string $anthropicConnection = null,
    ) {
        // here, where the mistake is made, and not in a worker later
        if (array_filter($tools, is_string(...)) !== $tools) {
            throw new InvalidArgumentException('A queued tool goes by its class name: extend '.self::class.' and return objects from tools().');
        }

        $this->lookToken = Str::random(20);
    }

    /**
     * The tools that answer the agent's calls, each a class name, an invokable object or a `Tool`, built anew in the worker.
     *
     * @return list<class-string|object|ToolContract>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * Decides on a call that needs a person's yes (`ask`), an MCP server's and a built-in tool's too: true allows it, false denies
     * it, a string denies it with that reason. Null leaves it, dispatches a `SessionCallWaiting` event, and is asked again at
     * each look.
     */
    public function confirm(SessionEvent $call): bool|string|null
    {
        return $this->confirm === null ? null : SessionEvents::confirming($this->confirm)($call, $this->sessionId);
    }

    /**
     * The connection the session belongs to.
     */
    public function client(AnthropicManager $manager): Connection
    {
        return $manager->connection($this->anthropicConnection);
    }

    /**
     * Each look is a job of its own, so this only lets one whose worker died be tried again, whatever the worker's `--tries`.
     */
    public function retryUntil(): int
    {
        return Date::now()->getTimestamp() + $this->until + 604_800;
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['anthropic', 'anthropic:session:'.$this->sessionId];
    }

    public function handle(AnthropicManager $manager): void
    {
        // a job queued from a sync one would run inside it, so that one looks to the end itself
        $isWhole = $this->job === null || $this->job instanceof SyncJob;
        $refusal = $isWhole ? null : $this->cannotLookAgain();

        // before it takes anything over: another job can be at work on the session
        if ($refusal !== null) {
            $this->fail(new LogicException($refusal));

            return;
        }

        if (! $this->takesOver()) {
            return;
        }

        $this->lookUntil ??= Date::now()->getTimestamp() + $this->until;
        $client = $this->client($manager);

        if ($isWhole) {
            $this->runWhole($client);

            return;
        }

        // the next look is the retry, where the client's own would sleep in the worker
        $runner = $this->runner($client->withOptions(['max_retries' => 0]));

        if ($this->lookState !== null) {
            $runner->resumeFrom($this->lookState, $this->lookDelay);
        }

        try {
            $calls = $runner->runWaiting(seconds: $this->timeout() === null ? 30 : max(1, intdiv($this->timeout(), 2)));
        } catch (Throwable $exception) {
            $wait = $runner->waitAfter($exception);

            match (true) {
                $wait !== null => $this->goOn($client->name, $runner, $this->lookState, max($wait, $this->every())),
                // refused for good, where another try gets the same answer; the app's own code may have met one that passes
                ($exception instanceof ErrorException || $exception instanceof OAuthException) && SessionFailure::wait($exception) === null => $this->fail($exception),
                default => throw $exception,
            };

            return;
        }

        $endedBy = $runner->endedBy() ?? ($this->isTimeUp() ? 'timeout' : null);

        // the next look first: a listener that throws doesn't leave the session alone
        if ($endedBy === null) {
            $state = $runner->state();
            // each look tells who waits again, and the cache whether it was told: this one may not get to it
            $this->goOn($client->name, $runner, ['told' => []] + $state, $runner->isCut() ? 0 : min(max($this->every(), intdiv($state['quiet'], 2)), max($this->every(), 30)));
        }

        $this->tell($client->name, $calls);

        if ($endedBy !== null) {
            $this->end($client->name, $endedBy, $runner);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        // the client can be what failed
        $connection = rescue(fn (): string => $this->client(app(AnthropicManager::class))->name, $this->anthropicConnection ?? AnthropicManager::DEFAULT, false);

        $this->end($connection, 'failed');
    }

    private function runWhole(Connection $client): void
    {
        $runner = $this->runner($client, $this->until);

        foreach ($runner as $call) {
            $this->tell($client->name, [$call]);
        }

        $this->end($client->name, $runner->endedBy() ?? 'timeout', $runner);
    }

    /**
     * Why this job can't queue its next look, if it can't.
     */
    private function cannotLookAgain(): ?string
    {
        // a chain or a batch would go on after the first look, with the agent still at work
        return match (true) {
            str_ends_with((string) $this->job?->getQueue(), '.fifo') => 'A FIFO queue can\'t delay a job, so the session would be asked without a pause: put '.static::class.' on a standard queue.',
            $this->chained !== [] => static::class.' looks at its session in one job after another, so a chain can\'t wait for it: dispatch what comes next from a SessionToolsEnded listener.',
            isset($this->batchId) => static::class.' looks at its session in one job after another, so a batch can\'t wait for it: dispatch it on its own.',
            default => null,
        };
    }

    private function runner(Connection $client, ?int $timeout = null): SessionToolRunner
    {
        return $client->sessions()->events()->toolRunner(
            $this->sessionId,
            $this->tools(),
            fn (SessionEvent $call): bool|string|null => $this->confirm($call),
            timeout: $timeout,
            // no tool of a job that was killed at its timeout still runs
            lostAfter: $this->timeout() === null ? 900 : $this->timeout() + 60,
        );
    }

    /**
     * The job's timeout, whose 0 is none to Laravel.
     */
    private function timeout(): ?int
    {
        return $this->timeout > 0 ? $this->timeout : null;
    }

    private function isTimeUp(): bool
    {
        return Date::now()->getTimestamp() >= $this->lookUntil;
    }

    private function every(): int
    {
        return max(1, $this->every);
    }

    /**
     * Queues the next look, unless a newer dispatch has taken over or the time is up.
     *
     * @param  array{mark: string, quiet: int, told: list<string>, refused: list<string>}|null  $state
     */
    private function goOn(string $connection, SessionToolRunner $runner, ?array $state, int $seconds): void
    {
        // a look that failed got no further than here
        if ($this->isTimeUp()) {
            $this->end($connection, 'timeout', $runner);

            return;
        }

        if (! $this->isInCharge()) {
            return;
        }

        // SQS takes no longer delay
        $seconds = min($seconds, 900);
        $next = clone $this;
        $next->job = null;
        $next->lookToken = Str::random(20);
        $next->lookParent = $this->lookToken;
        $next->lookState = $state;
        $next->lookDelay = $seconds;
        // where a worker found this one, however it was queued
        $next->connection ??= $this->job?->getConnectionName();
        $next->queue ??= $this->job?->getQueue();
        $next->delay($seconds);

        try {
            app(Bus::class)->dispatch($next);
        } catch (Throwable $exception) {
            // this one looks again itself, from what it knew
            report($exception);
            $this->release($seconds);
        }
    }

    /**
     * Dispatches the event of each call that waits for someone, once however often it's seen, and every one of them before a
     * listener's exception goes on.
     *
     * @param  list<SessionToolCall>  $calls
     */
    private function tell(string $connection, array $calls): void
    {
        $thrown = null;

        foreach ($calls as $call) {
            if ($call->outcome !== SessionToolCall::WAITING) {
                continue;
            }

            // a call can wait for a person first, and then for its tool
            $key = "anthropic:session-call-waiting:{$call->event->id}:".($call->needsConfirmation() ? 'person' : 'tool');

            if (! CallsInCache::store()->add($key, true, CallsInCache::SECONDS)) {
                continue;
            }

            try {
                event(new SessionCallWaiting($connection, $this->sessionId, $call->event->toArray(), $call->needsConfirmation()));
            } catch (Throwable $exception) {
                $failed = CallsInCache::store()->get("{$key}:failed");
                $failed = (is_numeric($failed) ? (int) $failed : 0) + 1;
                CallsInCache::store()->put("{$key}:failed", $failed, CallsInCache::SECONDS);

                // three times in all, as the job itself: the listeners that work hear it again each time
                if ($failed < 3) {
                    CallsInCache::store()->forget($key);
                }

                $thrown ??= $exception;
            }
        }

        if ($thrown !== null) {
            throw $thrown;
        }
    }

    private function end(string $connection, string $endedBy, ?SessionToolRunner $runner = null): void
    {
        // a newer dispatch goes on, and tells how that ends
        if (! $this->isInCharge()) {
            return;
        }

        CallsInCache::store()->forget($this->claim());

        event(new SessionToolsEnded(
            $connection,
            $this->sessionId,
            $endedBy,
            $runner?->stopReason(),
            array_map(fn (SessionEvent $call): array => $call->toArray(), $runner?->waiting() ?? []),
        ));
    }

    /**
     * Takes the session over, or says that another job has it: a new dispatch always does, and one that was queued by another,
     * or that a worker died on, only from that one or itself.
     */
    private function takesOver(): bool
    {
        $store = CallsInCache::store();
        $seconds = $this->until + 604_800;
        // not by its attempts, which a middleware that released it has used up
        $took = $this->claim().':'.$this->lookToken;
        $isNew = $this->lookParent === null && $store->get($took) === null;

        if (! $isNew && ! in_array($store->get($this->claim()), [null, $this->lookToken, $this->lookParent], true)) {
            return false;
        }

        $store->put($this->claim(), $this->lookToken, $seconds);

        // last, so a worker that dies before it leaves the dispatch a new one
        if ($isNew) {
            $store->put($took, true, $seconds);
        }

        return true;
    }

    private function isInCharge(): bool
    {
        return in_array(CallsInCache::store()->get($this->claim()), [null, $this->lookToken], true);
    }

    private function claim(): string
    {
        return "anthropic:session-tools:{$this->sessionId}";
    }
}
