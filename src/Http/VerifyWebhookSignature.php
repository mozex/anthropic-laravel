<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Http;

use Anthropic\Exceptions\WebhookException;
use Anthropic\Webhooks\Webhook;
use Anthropic\Webhooks\WebhookEvent;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a webhook delivery through only when its signature matches one of the `anthropic.webhooks.signing_key` secrets
 * (several, comma-separated or a list: each endpoint has its own, and a replaced secret stops working at once),
 * answering 400 otherwise, and puts its `WebhookEvent` on the request (`$request->attributes->get(WebhookEvent::class)`).
 * A signed body that isn't an event is reported and acknowledged: a retry would read no better, and an endpoint that
 * keeps failing is disabled, with every other event it takes.
 * It reads the raw body, since the signature covers its exact bytes.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::verified($request)) {
            return new Response('Invalid webhook delivery.', 400);
        }

        try {
            $request->attributes->set(WebhookEvent::class, Webhook::parseUnverified($request->getContent()));
        } catch (WebhookException $exception) {
            $id = $request->headers->get('webhook-id');
            report(new WebhookException("The webhook delivery [{$id}] is signed but isn't an event this package can read. It was acknowledged, so it won't be sent again.", previous: $exception));

            return new Response('', 204);
        }

        /** @var Response */
        return $next($request);
    }

    /**
     * Whether one of the configured secrets signed the delivery.
     */
    private static function verified(Request $request): bool
    {
        foreach (self::webhooks() as $webhook) {
            try {
                $webhook->verify($request->getContent(), $request->headers->all());

                return true;
            } catch (WebhookException) {
                // another endpoint's secret, or no endpoint's
            }
        }

        return false;
    }

    /**
     * A verifier per configured secret, read on each request, so a key set after boot (a test's) applies. A missing one
     * is the app's to fix, not the sender's: an exception reaches error tracking, where a 400 would look like forgeries.
     *
     * @return list<Webhook>
     */
    public static function webhooks(): array
    {
        $configured = config('anthropic.webhooks.signing_key');

        $secrets = match (true) {
            is_array($configured) => $configured,
            is_string($configured) => explode(',', $configured),
            default => [],
        };

        $webhooks = [];

        // loops, not closures: a malformed secret throws from the constructor, which redacts its argument, while a
        // closure or array_map() frame would carry the secrets into the trace error tracking sends
        foreach ($secrets as $secret) {
            if (is_string($secret) && trim($secret) !== '') {
                $webhooks[] = new Webhook($secret);
            }
        }

        if ($webhooks === []) {
            throw new RuntimeException('Set ANTHROPIC_WEBHOOK_SIGNING_KEY (anthropic.webhooks.signing_key) to the endpoint\'s whsec_ secret to receive Anthropic webhooks.');
        }

        return $webhooks;
    }
}
