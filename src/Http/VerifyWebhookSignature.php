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
 * It reads the raw body, since the signature covers its exact bytes.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $event = null;

        foreach (self::webhooks() as $webhook) {
            try {
                $event = $webhook->unwrap($request->getContent(), $request->headers->all());

                break;
            } catch (WebhookException) {
                // another endpoint's secret, or no endpoint's
            }
        }

        if ($event === null) {
            return new Response('Invalid webhook delivery.', 400);
        }

        $request->attributes->set(WebhookEvent::class, $event);

        /** @var Response */
        return $next($request);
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
