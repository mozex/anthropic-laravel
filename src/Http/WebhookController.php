<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Http;

use Anthropic\Laravel\Events\WebhookReceived;
use Anthropic\Webhooks\WebhookEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The route `Route::anthropicWebhooks()` registers: it dispatches `WebhookReceived` for the delivery the
 * `VerifyWebhookSignature` middleware let through, and answers 204. A listener that takes long belongs on the queue,
 * since Anthropic counts a delivery unanswered after a few seconds as failed.
 */
class WebhookController
{
    public function __invoke(Request $request, Dispatcher $events): Response
    {
        $event = $request->attributes->get(WebhookEvent::class);

        if (! $event instanceof WebhookEvent) {
            throw new LogicException('The anthropic.webhook middleware verifies a delivery before this controller reads it.');
        }

        $events->dispatch(new WebhookReceived($event));

        return new Response('', 204);
    }
}
