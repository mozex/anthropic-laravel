<?php

declare(strict_types=1);

use Anthropic\Exceptions\WebhookException;
use Anthropic\Laravel\Events\WebhookReceived;
use Anthropic\Laravel\Http\VerifyWebhookSignature;
use Anthropic\Laravel\Testing\InteractsWithAnthropicWebhooks;
use Anthropic\Webhooks\Webhook;
use Anthropic\Webhooks\WebhookEvent;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class, InteractsWithAnthropicWebhooks::class);

// The events are the webhooks guides' examples; the key is Standard Webhooks' test key.

/**
 * The organization webhooks guide's event.
 *
 * @return array<string, mixed>
 */
function enforcementWebhook(): array
{
    return [
        'type' => 'event',
        'id' => 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c',
        'created_at' => '2026-10-15T17:02:41Z',
        'data' => [
            'type' => 'user_profile.enforcement_action_opened',
            'id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9',
            'enforcement_action_id' => 'enac_011CZkZEq4TnWb7xLfRgPm2v',
            'organization_id' => 'org_011CZkZBj9RsYd3wNcHvKq6t',
        ],
    ];
}

class UpgradedAppCsrf extends VerifyCsrfToken {}

beforeEach(function () {
    // the web group's cookies need one, as every app has
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'anthropic.webhooks.signing_key' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']);
    Route::middleware('web')->group(fn () => Route::anthropicWebhooks());
});

test('the route takes a delivery in the web group without a CSRF token, and verifies it first', function () {
    // the HTTP kernel hands the router its groups, the web one with its CSRF check
    app(Kernel::class);
    // a route added after boot is found by name once the lookups are refreshed
    Route::getRoutes()->refreshNameLookups();
    $route = Route::getRoutes()->getByName('anthropic.webhooks');
    $csrf = fn (mixed $middleware): bool => is_string($middleware) && (is_a($middleware, 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery', true) || is_a($middleware, 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', true));

    expect($route)->not->toBeNull()
        ->and($route?->methods())->toContain('POST')
        ->and($route?->uri())->toBe('anthropic/webhooks')
        // the group checks CSRF, so leaving it out is what lets Anthropic's deliveries in
        ->and(array_filter(app('router')->getMiddlewareGroups()['web'], $csrf))->not->toBeEmpty()
        ->and(array_filter(app('router')->gatherRouteMiddleware($route), $csrf))->toBeEmpty()
        ->and(app('router')->gatherRouteMiddleware($route))->toContain(VerifyWebhookSignature::class)
        ->and($route?->getActionName())->toBe('Anthropic\Laravel\Http\WebhookController@__invoke');

    // an app upgraded from Laravel 10 keeps its own VerifyCsrfToken in the group
    app('router')->pushMiddlewareToGroup('web', UpgradedAppCsrf::class);

    expect(app('router')->getMiddlewareGroups()['web'])->toContain(UpgradedAppCsrf::class)
        ->and(app('router')->gatherRouteMiddleware($route))->not->toContain(UpgradedAppCsrf::class);
});

test('a signed delivery dispatches WebhookReceived with its event and gets a 204', function () {
    Event::fake([WebhookReceived::class]);

    $this->postAnthropicWebhook(enforcementWebhook())->assertNoContent();

    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $received): bool => $received->event->id === 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c'
        && $received->event->data->type === 'user_profile.enforcement_action_opened'
        && $received->event->data->enforcementActionId === 'enac_011CZkZEq4TnWb7xLfRgPm2v');
});

test('a delivery signed with another key, for another body or too long ago gets a 400 and dispatches nothing', function (Closure $headers) {
    Event::fake([WebhookReceived::class]);
    $body = json_encode(enforcementWebhook(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $server = $this->transformHeadersToServerVars(['Content-Type' => 'application/json', ...$headers($body)]);

    $this->call('POST', 'anthropic/webhooks', [], [], [], $server, $body)->assertStatus(400)->assertSeeText('Invalid webhook delivery.');

    Event::assertNotDispatched(WebhookReceived::class);
})->with([
    'another key' => [fn (string $body) => (new Webhook('whsec_'.base64_encode('another key of thirty-two bytes!')))->headers($body)],
    'another body' => [fn (string $body) => (new Webhook('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'))->headers($body.' ')],
    'too long ago' => [fn (string $body) => (new Webhook('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'))->headers($body, timestamp: time() - 301)],
    'no signature' => [fn (string $body) => []],
]);

test('a refused delivery is logged with its reason, once a minute for each, and nothing the sender wrote', function () {
    Log::spy();
    $body = json_encode(enforcementWebhook(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $webhook = new Webhook('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw');
    $post = fn (array $headers) => $this->call('POST', 'anthropic/webhooks', [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'application/json', ...$headers]), $body)->assertStatus(400);

    // anyone's posts, then a real delivery this server's clock makes too old
    $post(['webhook-id' => 'forged-id']);
    $post(['webhook-id' => 'forged-id']);
    $post($webhook->headers($body, timestamp: time() - 600));
    $post($webhook->headers($body, timestamp: time() - 700));

    Log::shouldHaveReceived('warning')->twice();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'was refused: A webhook delivery carries the webhook-id') && ! str_contains($message, 'forged-id') && $context === [])->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'too old') && str_contains($message, "this server's clock"))->once();

    $this->travel(61)->seconds();
    $post(['webhook-id' => 'forged-id']);

    Log::shouldHaveReceived('warning')->times(3);
});

test('a cache store that keeps nothing logs each refusal rather than none', function () {
    config(['cache.stores.nothing' => ['driver' => 'null'], 'cache.default' => 'nothing']);
    Log::spy();

    foreach (range(1, 2) as $delivery) {
        $this->call('POST', 'anthropic/webhooks', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(400);
    }

    Log::shouldHaveReceived('warning')->twice();
});

test('a cache or a log that fails leaves the answer a 400', function (Closure $break) {
    $break();

    $this->call('POST', 'anthropic/webhooks', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(400);
})->with([
    'the cache' => [fn () => Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('Connection refused'))],
    'the log' => [fn () => Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Disk full'))],
]);

test('the route takes another path and name', function () {
    app('router')->setRoutes(new RouteCollection);
    Route::anthropicWebhooks('hooks/claude', 'hooks.claude');
    Route::getRoutes()->refreshNameLookups();

    expect(Route::getRoutes()->getByName('hooks.claude')?->uri())->toBe('hooks/claude')
        ->and(Route::has('anthropic.webhooks'))->toBeFalse();
});

test('each endpoint\'s secret verifies its own deliveries, several in the key comma-separated or as a list', function () {
    Event::fake([WebhookReceived::class]);
    $other = 'whsec_'.base64_encode('another key of thirty-two bytes!');

    $body = json_encode(enforcementWebhook(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    // signed with the second secret, so the first one's failure is passed over
    $server = $this->transformHeadersToServerVars(['Content-Type' => 'application/json', ...(new Webhook('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'))->headers($body)]);

    config(['anthropic.webhooks.signing_key' => $other.',whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']);
    $this->call('POST', 'anthropic/webhooks', [], [], [], $server, $body)->assertNoContent();

    config(['anthropic.webhooks.signing_key' => [$other, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']]);
    $this->call('POST', 'anthropic/webhooks', [], [], [], $server, $body)->assertNoContent();

    Event::assertDispatchedTimes(WebhookReceived::class, 2);
});

test('a malformed signing key is the app\'s error too, beside a valid one, its trace holding neither', function () {
    // as the built-in default has it, so the trace keeps each frame's arguments
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    config(['anthropic.webhooks.signing_key' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw,whsec_not base64!']);
    $this->withoutExceptionHandling();
    $thrown = null;

    try {
        $this->call('POST', 'anthropic/webhooks', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
    } catch (WebhookException $e) {
        $thrown = $e;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    }

    $arguments = (string) json_encode(array_column($thrown?->getTrace() ?? [], 'args'), JSON_PARTIAL_OUTPUT_ON_ERROR);

    expect($thrown?->getMessage())->toBe("A webhook signing secret is the endpoint's whsec_ value, base64 after the prefix.")
        ->and($arguments)->not->toContain('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')
        ->and($arguments)->not->toContain('not base64');
});

test('the test helper posts to the route wherever the app registered it', function () {
    app('router')->setRoutes(new RouteCollection);
    // as routes/api.php's prefix puts it
    Route::prefix('api')->group(fn () => Route::anthropicWebhooks());
    Route::getRoutes()->refreshNameLookups();
    Event::fake([WebhookReceived::class]);

    $response = $this->postAnthropicWebhook(enforcementWebhook())->assertNoContent();

    expect($response->baseRequest->path())->toBe('api/anthropic/webhooks');
});

test('a delivery without the deprecated data.id goes through, its resource read from the field that replaces it', function () {
    Event::fake([WebhookReceived::class]);
    // composed: the guide's event as the webhooks reference has it once the deprecated `id` is gone
    $event = enforcementWebhook();
    $event['data'] = ['type' => 'user_profile.enforcement_action_opened', 'user_profile_id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9', 'organization_id' => null];

    $this->postAnthropicWebhook($event)->assertNoContent();

    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $received): bool => $received->event->data->id === 'uprof_011CZkZCu8hGbp5mYRQgUmz9');
});

test('a delivery whose signature verifies but that isn\'t an event is reported and acknowledged, never answered as forged', function () {
    Exceptions::fake();
    Event::fake([WebhookReceived::class]);

    // composed: signed with the endpoint's secret, so a retry would read no better
    $this->postAnthropicWebhook('{"type":"event","id":"whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c"}')->assertNoContent();

    Event::assertNotDispatched(WebhookReceived::class);
    // the report is the only trace of the event, so it names it
    Exceptions::assertReported(fn (WebhookException $e): bool => str_contains($e->getMessage(), 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c')
        && str_contains((string) $e->getPrevious()?->getMessage(), 'Error parsing webhook body'));
});

test('a missing signing key is the app\'s error, not a 400', function () {
    config(['anthropic.webhooks.signing_key' => null]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->call('POST', 'anthropic/webhooks', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'))
        ->toThrow(RuntimeException::class, 'Set ANTHROPIC_WEBHOOK_SIGNING_KEY');
});

test('the anthropic.webhook middleware guards a route of your own, the event on the request', function () {
    Route::post('hooks/claude', fn (Request $request) => $request->attributes->get(WebhookEvent::class)?->data->id)->middleware('anthropic.webhook');

    $this->postAnthropicWebhook(enforcementWebhook(), 'hooks/claude')->assertOk()->assertSeeText('uprof_011CZkZCu8hGbp5mYRQgUmz9');
});

test('the test helper signs the exact bytes it sends, and sets a key when none is configured', function () {
    config(['anthropic.webhooks.signing_key' => null]);
    Event::fake([WebhookReceived::class]);
    // composed: the guide's event laid out with spaces, which a decode and encode again would drop
    $body = "{ \"type\": \"event\", \"id\": \"whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c\", \"created_at\": \"2026-10-15T17:02:41Z\",\n  \"data\": {\"type\": \"user_profile.enforcement_action_opened\", \"id\": \"uprof_011CZkZCu8hGbp5mYRQgUmz9\"} }";

    $this->postAnthropicWebhook($body)->assertNoContent();

    expect(config('anthropic.webhooks.signing_key'))->toStartWith('whsec_');
    Event::assertDispatched(WebhookReceived::class);
});
