<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Ledger;

use Anthropic\Laravel\Budgets\Budget;
use Anthropic\Laravel\Events\UsageRecorded;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Testing\Fakes\Fake;
use Throwable;

/**
 * The client's stream completion handler: once a stream ends or is dropped, it adds its tokens to Context with
 * `anthropic.context`, as the middleware does for a non-streamed answer, charges what the stream used to the enforced
 * token budgets and dispatches `UsageRecorded` with it. A stream that read nothing records nothing, and a failure to
 * record never reaches the stream's reader.
 *
 * @internal
 */
class RecordsStreamUsage
{
    /**
     * @param  Closure(): ?Dispatcher  $events  null in a container without one
     * @param  (Closure(): Context)|null  $context  with `anthropic.context` on
     */
    public function __construct(
        private readonly Closure $events,
        private readonly string $connection,
        private readonly ?Closure $context = null,
    ) {}

    /**
     * @param  StreamResponse<CreateStreamedResponse>  $stream
     */
    public function __invoke(StreamResponse $stream): void
    {
        $usage = $stream->usage();

        if ($usage === []) {
            return;
        }

        // Before the event, as a non-streamed answer's are, and apart from it, so a listener that throws or a queue that's
        // down can't leave them out.
        if ($this->context !== null) {
            try {
                Tokens::addTo(($this->context)(), $usage);
            } catch (Throwable $e) {
                report($e);
            }
        }

        try {
            $events = ($this->events)();
            $attribution = Attribution::current();
            $listening = $events !== null && ($events instanceof Fake || $events->hasListeners(UsageRecorded::class));

            if ($listening || $attribution['budgets'] !== []) {
                $recorded = new UsageRecorded($this->connection, $stream->model(), $stream->meta()->requestId, $usage, $stream->durationMs(), false, $stream->completed(), ...$attribution, at: Date::now()->getTimestamp());
                Budget::chargeRecorded($recorded);

                if ($listening) {
                    $events->dispatch($recorded);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
