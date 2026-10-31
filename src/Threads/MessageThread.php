<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Threads;

use Anthropic\Laravel\Resources\Messages;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Threads\MessageThread as ClientMessageThread;
use LogicException;

/**
 * The client's message thread over a connection's Messages resource, so a streamed turn is the package's stream
 * (`toEventStream()` and the rest) and every turn goes through the ledger, budgets and events.
 */
class MessageThread extends ClientMessageThread
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    public function __construct(Messages $messages, array $parameters = [], bool $continueUnthreaded = false)
    {
        parent::__construct($messages, $parameters, $continueUnthreaded);
    }

    /**
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters
     */
    public function sendStream(array|CreateResponse|null $messages = null, array $parameters = []): StreamResponse
    {
        $stream = parent::sendStream($messages, $parameters);

        // the resource's createStreamed() always gives the package's stream
        if (! $stream instanceof StreamResponse) {
            throw new LogicException('A thread over the Messages resource streams the package\'s StreamResponse, '.$stream::class.' given.');
        }

        return $stream;
    }
}
