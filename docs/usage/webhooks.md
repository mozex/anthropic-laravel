---
title: Webhooks
weight: 10
---

Anthropic can post events to your app instead of you polling: a [Managed Agents](./managed-agents.md) session going idle, an agent or a vault changing, an encryption key or a storage bucket of yours failing (`external_key.*`, `external_storage.*`), or an enforcement action opening on one of your [user profiles](./user-profiles.md) (those last events aren't sent yet). The package gives you the route, verifies every delivery's signature, and hands you each event as a Laravel event. Webhooks are in beta.

## Receiving deliveries

Create the endpoint in the Console (or, for encryption key, storage and user profile events, with the Admin API's organization webhooks) and put the `whsec_` signing secret you get once in your `.env`. With several endpoints, list their secrets comma-separated; each delivery is checked against them all:

```env
ANTHROPIC_WEBHOOK_SIGNING_KEY=whsec_...

# several endpoints: no spaces, or .env won't load
ANTHROPIC_WEBHOOK_SIGNING_KEY=whsec_...,whsec_...
```

The official SDKs read this variable as one secret, so a process outside Laravel that shares the `.env` (or the plain PHP `\Anthropic::webhook()`) needs one of its own.

Then register the route in `routes/web.php` (`Route::anthropicWebhooks($uri, $name)` takes another path and route name):

```php
use Illuminate\Support\Facades\Route;

Route::anthropicWebhooks(); // POST /anthropic/webhooks, named anthropic.webhooks
```

The endpoint's URL is then `https://your-app.com/anthropic/webhooks` (in `routes/api.php` it gets the `/api` prefix). Register it exactly so, with `https`, your canonical host and no slash at the end: a redirect disables the endpoint at once, and Laravel's own `.htaccess` redirects a trailing slash. The route skips the CSRF check, since Anthropic sends no token, and answers a delivery whose signature doesn't verify, or that was signed more than five minutes ago, with a `400`. Your log gets the reason as a warning, at most once a minute for each reason, so a replaced secret or a server clock that drifted shows up before the endpoint is disabled. A missing or malformed signing key throws, so it shows up in your error tracking instead of as a stream of rejected deliveries. A signed delivery the package can't read as an event is reported there too, by its ID, and answered with a `204`, because a retry would read no better and Anthropic disables an endpoint that keeps failing. A `config/anthropic.php` published by an earlier release needs the `webhooks` array; `php artisan anthropic:install` names the keys yours lacks.

## Handling events

Each verified delivery dispatches `Anthropic\Laravel\Events\WebhookReceived`. Its event carries IDs, not objects, so fetch what changed. Queue the listener: the route answers `204` right away, and organization webhooks count a delivery unanswered after five seconds as failed.

```php
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Laravel\Events\WebhookReceived;
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Contracts\Queue\ShouldQueue;

class SyncClaudeRestrictions implements ShouldQueue
{
    public function handle(WebhookReceived $received): void
    {
        $event = $received->event;

        if (! str_starts_with($event->data->type, 'user_profile.enforcement_action_')) {
            return;
        }

        try {
            $profile = Anthropic::userProfiles()->retrieve($event->data->id);
        } catch (NotFoundException) {
            return; // deleted since
        }

        User::where('anthropic_profile_id', $profile->id)
            ->update(['claude_restricted' => $profile->enforcementStatus !== 'unrestricted']);
    }
}
```

A retry sends the same `$event->id`, and events can arrive out of order. Reading the resource's current state, as above, handles both. A listener that does something once, such as sending an email, should remember the events it has finished:

```php
public function handle(WebhookReceived $received): void
{
    $done = 'anthropic-webhook:'.self::class.':'.$received->event->id;

    if (Cache::has($done)) {
        return;
    }

    Mail::to('trust@example.com')->send(new RestrictionOpened($received->event->data->id));

    Cache::put($done, true, now()->addDay());
}
```

Store the key after the work, under the listener's own name. Stored first, a job that fails once would skip its own retry and the event would be lost.

To verify deliveries on a route of your own, in `routes/api.php` (where there's no CSRF check), use the `anthropic.webhook` middleware and read the event from the request. Only a verified event reaches the route:

```php
use Anthropic\Webhooks\WebhookEvent;

Route::post('hooks/claude', function (Request $request) {
    $event = $request->attributes->get(WebhookEvent::class);

    // ...

    return response()->noContent();
})->middleware('anthropic.webhook');
```

## Testing

`InteractsWithAnthropicWebhooks` posts a delivery signed with your configured key (or a test key it sets), byte for byte:

```php
use Anthropic\Laravel\Events\WebhookReceived;
use Anthropic\Laravel\Testing\InteractsWithAnthropicWebhooks;
use Illuminate\Support\Facades\Event;

uses(InteractsWithAnthropicWebhooks::class);

it('records an enforcement action', function () {
    Event::fake([WebhookReceived::class]);

    $this->postAnthropicWebhook([
        'type' => 'event',
        'id' => 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c',
        'created_at' => '2026-10-15T17:02:41Z',
        'data' => ['type' => 'user_profile.enforcement_action_opened', 'id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9'],
    ])->assertNoContent();

    Event::assertDispatched(WebhookReceived::class);
});
```

---

For the event fields and verifying in plain PHP, see the [Webhooks page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/webhooks) or the [Managed Agents webhooks guide](https://platform.claude.com/docs/en/managed-agents/webhooks) on the Anthropic docs.
