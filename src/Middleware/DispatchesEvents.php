<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Middleware;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Laravel\Budgets\Budget;
use Anthropic\Laravel\Budgets\ResumeApprovals;
use Anthropic\Laravel\Events\RateLimited;
use Anthropic\Laravel\Events\RequestFailed;
use Anthropic\Laravel\Events\RequestSending;
use Anthropic\Laravel\Events\ResponseReceived;
use Anthropic\Laravel\Events\UsageRecorded;
use Anthropic\Laravel\Ledger\Attribution;
use Anthropic\Laravel\Middleware\Concerns\ReadsMessages;
use Anthropic\Responses\Meta\MetaInformation;
use Closure;
use Exception;
use Http\Discovery\Psr17Factory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException as LaravelConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed as LaravelConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending as LaravelRequestSending;
use Illuminate\Http\Client\Events\ResponseReceived as LaravelResponseReceived;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Http\Client\Response as LaravelResponse;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Testing\Fakes\Fake;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Throwable;

/**
 * Holds a call to the token budgets `Budget::enforce()` set (refused before it's sent once one is used up, charged to
 * each as it's billed), and dispatches the package's events around every HTTP attempt, a retry included:
 * `RequestSending`, then `ResponseReceived`, or `RequestFailed` (and `RateLimited` on a 429). With `$laravelEvents`,
 * it also dispatches Laravel's own `RequestSending`, then `ResponseReceived` or `ConnectionFailed`, always as a pair,
 * which Telescope records. No event carries the API key, a token or another credential, in a header or a body (an MCP
 * server's `authorization_token`, a vault's, the signing secret or the enrollment URL an answer gives), and only JSON
 * bodies are read. An event nobody listens to isn't built, except the `UsageRecorded` an enforced budget is charged from.
 */
class DispatchesEvents
{
    use ReadsMessages;

    /**
     * @param  Closure(): Dispatcher  $events  resolved on each attempt, so an `Event::fake()` set later still applies
     */
    public function __construct(
        private readonly Closure $events,
        private readonly string $connection = 'default',
        private readonly bool $laravelEvents = false,
        private readonly ?ResumeApprovals $approvals = null,
    ) {}

    /**
     * @param  Closure(RequestInterface): ResponseInterface  $next
     */
    public function __invoke(RequestInterface $request, Closure $next): ResponseInterface
    {
        $events = ($this->events)();
        $listening = [];

        foreach ([RequestSending::class, ResponseReceived::class, RequestFailed::class, RateLimited::class, UsageRecorded::class] as $event) {
            if ($events instanceof Fake || $events->hasListeners($event)) {
                $listening[$event] = true;
            }
        }

        // A used-up budget refuses a billed call (a Messages request or a batch) before it's sent, but never a retry of a
        // resuming one it let through.
        $budgets = Attribution::current()['budgets'];
        $path = $request->getUri()->getPath();
        $posted = $request->getMethod() === 'POST';
        // a usage report's path ends the same way, and is read with a GET
        $messages = $posted && str_ends_with($path, '/messages');

        if ($budgets !== [] && $posted && ($messages || str_ends_with($path, '/messages/batches')) && $this->approvals?->covers(static fn (): ?array => self::json($request)) !== true) {
            Budget::ensureEach(Budget::all($budgets));
        }

        // A budget charges a Messages answer even when nothing listens, so that answer is read too.
        if ($listening === [] && ! $this->laravelEvents && ($budgets === [] || ! $messages)) {
            return $next($request);
        }

        $method = $request->getMethod();
        $uri = (string) $request->getUri()->withUserInfo('')->withQuery('');
        // Built only when something reads it: the package's RequestSending, or Laravel's events.
        $public = isset($listening[RequestSending::class]) || $this->laravelEvents ? self::withoutSecrets($request) : $request;
        $started = hrtime(true);

        if (isset($listening[RequestSending::class])) {
            $events->dispatch(new RequestSending($this->connection, $method, $uri, self::headers($public), self::json($public)));
        }

        if ($this->laravelEvents) {
            $events->dispatch(new LaravelRequestSending(new LaravelRequest($public)));
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            // Any failure, a stray request under Http::preventStrayRequests() or an app middleware's included, so
            // Laravel's RequestSending is always paired.
            $message = self::withoutUrlSecrets($exception->getMessage());

            if (isset($listening[RequestFailed::class])) {
                $errorType = match (true) {
                    $exception instanceof TimeoutException => 'client_timeout_error',
                    $exception instanceof ConnectionException => 'connection_error',
                    default => 'transport_error',
                };

                $events->dispatch(new RequestFailed($this->connection, $method, $uri, null, $errorType, $message, null, self::since($started)));
            }

            if ($this->laravelEvents) {
                // Without the exception behind it or a trace, whose arguments (kept when `zend.exception_ignore_args` is
                // off) hold the request as sent: the key, and the URL's query.
                $failure = new LaravelConnectionException($message);
                (new ReflectionProperty(Exception::class, 'trace'))->setValue($failure, []);

                $events->dispatch(new LaravelConnectionFailed(new LaravelRequest($public), $failure));
            }

            throw $exception;
        }

        $duration = self::since($started);
        $status = $response->getStatusCode();

        // An error answer is buffered, so its body can be read here and by the client after.
        if ($status >= 400 && ! $response->getBody()->isSeekable()) {
            $response = $response->withBody((new Psr17Factory)->createStream(self::received($response->getBody())));
        }

        $body = self::isStreamed($response) ? null : self::json($response);
        $meta = MetaInformation::from($response->getHeaders());

        // A billed Messages answer, charged and recorded before any other listener runs, so one that throws can't skip
        // it; a stream records its usage once it ends, through the client's completion handler. The API has billed
        // this answer, so a queue that's down or a listener that throws is reported, never failing the call.
        $attribution = Attribution::current();

        if ((isset($listening[UsageRecorded::class]) || $attribution['budgets'] !== []) && $status === 200 && is_array($body['usage'] ?? null) && $messages) {
            $usage = new UsageRecorded($this->connection, is_string($body['model'] ?? null) ? $body['model'] : null, $meta->requestId, $body['usage'], $duration, false, true, ...$attribution, at: Date::now()->getTimestamp());
            Budget::chargeRecorded($usage);

            if (isset($listening[UsageRecorded::class])) {
                try {
                    $events->dispatch($usage);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        if (isset($listening[ResponseReceived::class])) {
            $events->dispatch(new ResponseReceived(
                $this->connection,
                $method,
                $uri,
                $status,
                self::headers($response->withoutHeader('Set-Cookie')),
                $body === null ? null : self::redacted($body),
                is_array($body['usage'] ?? null) ? $body['usage'] : null,
                $meta->toArray(),
                $duration,
            ));
        }

        if ($status >= 400) {
            // A gateway may give its error as text, and a cloud platform's own layer a top-level message.
            $error = $body['error'] ?? null;
            $error = is_array($error) ? $error : ['message' => is_string($error) ? $error : ($body['message'] ?? $body['Message'] ?? null)];
            $message = $error['message'] ?? null;

            if (isset($listening[RequestFailed::class])) {
                $events->dispatch(new RequestFailed(
                    $this->connection,
                    $method,
                    $uri,
                    $status,
                    is_string($error['type'] ?? null) ? $error['type'] : null,
                    is_string($message) && $message !== '' ? self::withoutUrlSecrets($message) : "The API answered with a {$status}.",
                    self::requestId($response, $body),
                    $duration,
                ));
            }

            if ($status === 429 && isset($listening[RateLimited::class])) {
                $details = is_array($error['details'] ?? null) ? $error['details'] : [];
                $errorCode = $details['error_code'] ?? null;

                $events->dispatch(new RateLimited($this->connection, $method, $uri, $meta->retryAfter, is_string($errorCode) ? $errorCode : null, $meta->toArray()));
            }
        }

        if ($this->laravelEvents) {
            // A stream's too, as Laravel's own client sends it: a listener that reads the body drains the stream.
            $events->dispatch(new LaravelResponseReceived(new LaravelRequest($public), new LaravelResponse(self::withoutBodySecrets($response->withoutHeader('Set-Cookie')))));
        }

        return $response;
    }
}
