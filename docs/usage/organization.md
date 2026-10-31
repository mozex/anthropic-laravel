---
title: Admin API
weight: 10
---

The Admin API manages your organization: its members, invites, API keys and rate limits. It takes an Admin API key, which starts with `sk-ant-admin` and which only an admin can create, in the Console. Put it in `.env`:

```dotenv
ANTHROPIC_ADMIN_KEY=sk-ant-admin...
```

`config/anthropic.php` reads it as `admin_key` (`php artisan anthropic:install` adds the `.env` line, commented out). `Anthropic::organization()` then gives you the Admin API, with the names the official SDKs use:

```php
use Anthropic\Laravel\Facades\Anthropic;

$organization = Anthropic::organization()->retrieve();
$organization->name; // 'Organization Name'

$developers = Anthropic::organization()->users()->list(['roles' => ['developer']]);
```

The admin key goes only with these calls, and the default connection's `workspace_id` never goes with them, since the key belongs to the organization. Without `admin_key`, `Anthropic::organization()` throws and names the variable to set.

## Offboarding a member

A queued listener on an event of your own removes someone from the organization when they leave your company:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Contracts\Queue\ShouldQueue;

class RemoveFromClaudeOrganization implements ShouldQueue
{
    public function handle(EmployeeLeft $event): void
    {
        $members = Anthropic::organization()->users()->list(['email' => $event->employee->email]);

        foreach ($members->data as $member) {
            Anthropic::organization()->users()->remove($member->id);
        }
    }
}
```

Invites work the same way: `invites()->create(['email' => ..., 'role' => 'developer'])` when someone joins, `invites()->delete($id)` for one still pending.

## Keys about to expire

A daily check walks every active key with `iterate()`, which fetches the next page only when the loop gets there:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    foreach (Anthropic::organization()->apiKeys()->iterate(['status' => 'active']) as $key) {
        if ($key->expiresAt !== null && now()->addWeek()->isAfter($key->expiresAt)) {
            Log::warning('An Anthropic API key expires within a week', [
                'key' => $key->name,
                'workspace' => $key->workspaceId(),
                'expires_at' => $key->expiresAt,
            ]);
        }
    }
})->daily();
```

`workspaceId()` reads the key's `scope`, so it gives the Default Workspace's real ID too, and `null` for a key that works across workspaces.

## Rate limits

Your limits change rarely, so cache them rather than asking on every request:

```php
use Illuminate\Support\Facades\Cache;

$opus = Cache::remember('anthropic:rate-limits:claude-opus-5-5', now()->addHour(), fn () => Anthropic::organization()
    ->rateLimits()
    ->list(['model' => 'claude-opus-5-5'])
    ->toArray()['data'][0]);

$opus['limits']; // [['type' => 'requests_per_minute', 'value' => 4000], ...]
```

A `model` the organization has no limits for is a 404, which throws `NotFoundException`.

## Other endpoints and API versions

`Anthropic::organization()` covers the endpoints above. For an Admin endpoint the package has no method for yet, or to read with API version `2026-10-21` (which drops a key's top-level `workspace_id` and a rate limit's `group_type`), add a connection holding the admin key. It has `request()` and `withOptions()` like any other:

```php
// config/anthropic.php
'connections' => [
    'admin' => ['api_key' => env('ANTHROPIC_ADMIN_KEY'), 'workspace_id' => null],
],
```

```php
$keys = Anthropic::connection('admin')
    ->withOptions(['api_version' => '2026-10-21'])
    ->organization()
    ->apiKeys()
    ->list();
```

## Testing

`Anthropic::fake()` answers `Anthropic::organization()` too, and records its calls on the `organization` connection:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Organization\Users;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\UserListResponse;

$fake = Anthropic::fake([
    UserListResponse::fake(['data' => [['email' => 'jane@example.com']]]),
    DeletedUserResponse::fake(),
]);

(new RemoveFromClaudeOrganization)->handle(new EmployeeLeft($employee));

$fake->assertSentOn('organization', Users::class, 2);
```

---

For every field and filter, see the [Admin API page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/organization) or Anthropic's [Admin API guide](https://platform.claude.com/docs/en/manage-claude/admin-api).
