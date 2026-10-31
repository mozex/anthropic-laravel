<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Testing;

use Anthropic\Laravel\Http\VerifyWebhookSignature;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * For a test that posts webhook deliveries to the app: each is signed with the first `anthropic.webhooks.signing_key`
 * secret, or with a key of its own the helper sets there when none is configured, and sent with exactly the bytes it
 * signed.
 */
trait InteractsWithAnthropicWebhooks
{
    /**
     * Posts a signed delivery of this event (an array encoded as JSON, or the body as it is) to the `anthropic.webhooks`
     * route wherever the app registered it, or to the URI given (a route on its own domain, with a parameter, or under
     * another name needs it).
     *
     * @param  array<string, mixed>|string  $event
     * @return TestResponse<Response>
     */
    protected function postAnthropicWebhook(array|string $event, ?string $uri = null): TestResponse
    {
        $body = is_string($event) ? $event : json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $webhook = VerifyWebhookSignature::webhooks()[0];
        } catch (RuntimeException) {
            config(['anthropic.webhooks.signing_key' => 'whsec_'.base64_encode(random_bytes(32))]);
            $webhook = VerifyWebhookSignature::webhooks()[0];
        }

        $uri ??= Route::has('anthropic.webhooks') ? route('anthropic.webhooks') : '/anthropic/webhooks';
        $headers = ['Content-Type' => 'application/json', ...$webhook->headers($body)];

        return $this->call('POST', $uri, [], $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars($headers), $body);
    }
}
