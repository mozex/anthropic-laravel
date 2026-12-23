<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\SessionEventsContract;
use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Contracts\SessionCallRecordContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Laravel\Sessions\CallsInCache;
use Anthropic\Resources\SessionEvents as ClientSessionEvents;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Testing\Resources\SessionEventsTestResource;
use Anthropic\Tools\Sessions\SessionToolRunner;
use Closure;
use Generator;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Throwable;

/**
 * A session's events, whose tool runner takes tools by class name, dispatches `ToolCalled`, and keeps in the cache which calls
 * ran. The PHP client's resource gets every other call, a fake's resource assertions included.
 *
 * @mixin ClientSessionEvents
 */
class SessionEvents implements SessionEventsContract
{
    use Concerns\RunsTools;

    private readonly SessionEventsContract $events;

    public function __construct(
        private readonly SessionsContract $sessions,
        private readonly string $connection = AnthropicManager::DEFAULT,
    ) {
        $this->events = $sessions->events();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $sessionId, array $parameters = []): SessionEventListResponse
    {
        return $this->events->list($sessionId, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionEvent, mixed, void>
     */
    public function iterate(string $sessionId, array $parameters = []): Generator
    {
        /** @var Generator<int, SessionEvent, mixed, void> */
        return $this->events->iterate($sessionId, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function send(string $sessionId, array $parameters): SentSessionEventsResponse
    {
        return $this->events->send($sessionId, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function stream(string $sessionId, array $parameters = []): SessionEventStream
    {
        return $this->events->stream($sessionId, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<array<string, mixed>>  $send
     * @param  (Closure(int): void)|null  $sleep
     * @return Generator<int, SessionEvent, mixed, void>
     */
    public function follow(string $sessionId, array $parameters = [], array $send = [], ?Closure $sleep = null): Generator
    {
        /** @var Generator<int, SessionEvent, mixed, void> */
        return $this->events->follow($sessionId, $parameters, $send, $sleep);
    }

    /**
     * The client's session tool runner: a tool given as a class name or an invokable object goes through `Anthropic::tool()`,
     * each call dispatches a `ToolCalled` event with the session's ID, an exception a tool throws is reported, while the agent
     * still gets it as an error, and `$confirm` can be the name of an invokable class the container builds. Which calls ran is
     * kept in the cache (`anthropic.session_tools.store`), so no other process runs one again; a fake's runner keeps it in
     * memory. `Sessions\RunSessionTools` is the queued one, which holds no worker while the agent works.
     *
     * @param  list<class-string|object|ToolContract>  $tools
     * @param  (Closure(SessionEvent, string): (bool|string|null))|class-string|null  $confirm
     * @param  (Closure(int): void)|null  $sleep
     */
    public function toolRunner(string $sessionId, array $tools = [], Closure|string|null $confirm = null, ?SessionCallRecordContract $record = null, int $wait = 0, ?int $timeout = null, int $lostAfter = 900, ?Closure $sleep = null): SessionToolRunner
    {
        $isFake = $this->events instanceof SessionEventsTestResource;
        $tools = array_map(fn (ToolContract|array $tool): ToolContract => $tool instanceof ToolContract ? $tool : throw new InvalidArgumentException('A session\'s tool runner takes tools it can run: a definition alone belongs in the agent.'), self::resolvedTools($tools));
        $arguments = [$sessionId, $tools, is_string($confirm) ? self::confirming($confirm) : $confirm, $record ?? ($isFake ? null : CallsInCache::make()), $wait, $timeout, $lostAfter, $sleep];

        $runner = $this->events instanceof ClientSessionEvents || $isFake
            ? $this->events->toolRunner(...$arguments)
            : new SessionToolRunner($this->sessions, ...$arguments);

        // the tool ran, so a listener that throws is reported, and the result goes out
        return $runner->onToolCall(function (array $call, array $result, ?Throwable $error): void {
            rescue(fn () => self::toolCalled($this->connection, $call, $result, $error));
        });
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->events->{$method}(...$parameters);
    }

    /**
     * An invokable class as a runner's `$confirm`; anything it returns but a yes, a no or a reason decides nothing.
     *
     * @internal for this resource and the queued runner
     *
     * @return Closure(SessionEvent, string): (bool|string|null)
     */
    public static function confirming(string $class): Closure
    {
        $instance = Container::getInstance()->make($class);

        if (! is_callable($instance)) {
            throw new InvalidArgumentException("The confirm class [{$class}] needs an __invoke() method, which gets the call and the session's ID.");
        }

        return function (SessionEvent $call, string $sessionId) use ($instance): bool|string|null {
            $decision = $instance($call, $sessionId);

            return is_bool($decision) || is_string($decision) ? $decision : null;
        };
    }
}
