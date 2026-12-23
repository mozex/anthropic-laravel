<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Http;

use Anthropic\Exceptions\WebhookException;
use Anthropic\Webhooks\Webhook;
use Anthropic\Webhooks\WebhookEvent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Lets a webhook delivery through only when its signature matches one of the `anthropic.webhooks.signing_key` secrets
 * (several, comma-separated or a list: each endpoint has its own, and a replaced secret stops working at once),
 * answering 400 otherwise with a warning in the log, and puts its `WebhookEvent` on the request
 * (`$request->attributes->get(WebhookEvent::class)`).
 * A signed body that isn't an event is reported and acknowledged: a retry would read no better, and an endpoint that
 * keeps failing is disabled, with every other event it takes.
 * It reads the raw body, since the signature covers its exact bytes.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $refusal = self::refusal($request);

        if ($refusal !== null) {
            self::logRefusal($refusal);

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
     * Why no configured secret verifies the delivery, or null when one does. Headers that are missing or a time out of the
     * tolerance fail every secret alike, so the last one's reason is each one's.
     */
    private static function refusal(Request $request): ?string
    {
        $refusal = null;

        foreach (self::webhooks() as $webhook) {
            try {
                $webhook->verify($request->getContent(), $request->headers->all());

                return null;
            } catch (WebhookException $exception) {
                // another endpoint's secret, or no endpoint's
                $refusal = $exception->getMessage();
            }
        }

        return $refusal;
    }

    /**
     * A clock that drifted or a secret that was replaced refuses every delivery until the endpoint is disabled, so the
     * reason is logged: nothing the sender wrote, and each reason at most once a minute, since anyone can post here and a
     * forged delivery mustn't hide another reason. A cache or a log that fails never changes the answer.
     */
    private static function logRefusal(string $refusal): void
    {
        try {
            $key = 'anthropic:webhook-refused:'.md5($refusal);

            // a store that keeps nothing says so by adding nothing: logged each time rather than never
            if (Cache::add($key, true, 60) || ! Cache::has($key)) {
                Log::warning("An Anthropic webhook delivery was refused: {$refusal} If Anthropic sent it, check anthropic.webhooks.signing_key and this server's clock: an endpoint that keeps refusing is disabled.");
            }
        } catch (Throwable) {
            // the 400 still goes
        }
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
