---
title: Admin API
weight: 10
---

The Admin API manages your organization (its members, workspaces, invites, API keys and rate limits) and reports what it spends. It takes an Admin API key, which starts with `sk-ant-admin` and which only an admin can create, in the Console. Put it in `.env`:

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

## A workspace per team

An organization has at most 100 workspaces by default (archived ones don't count), so this suits a handful of teams, not one per customer: for that, see [User Profiles](./user-profiles.md). A queued job gives a team a workspace of its own and keeps its ID in a nullable `anthropic_workspace_id` column. `ShouldQueueAfterCommit` waits for the transaction that created the team, so the worker finds it:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

class CreateTeamWorkspace implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(public Team $team) {}

    public function handle(): void
    {
        // a job run twice skips a team that has one
        if ($this->team->anthropic_workspace_id !== null) {
            return;
        }

        $workspace = Anthropic::organization()->workspaces()->create(['name' => $this->team->name]);

        $this->team->forceFill(['anthropic_workspace_id' => $workspace->id])->save();
    }
}
```

Once the job has stored the ID, the members and rate-limit calls take it first:

```php
use Anthropic\Laravel\Facades\Anthropic;

$workspaces = Anthropic::organization()->workspaces();

$workspaces->members()->add($team->anthropic_workspace_id, [
    'user_id' => $userId, // the member's user_... ID: users()->list(['email' => ...]) finds it
    'workspace_role' => 'workspace_developer',
]);

// every limit the workspace gets; without include_inherited, only its own overrides
$limits = $workspaces->rateLimits()->list($team->anthropic_workspace_id, ['include_inherited' => true]);
```

The member has to be in the organization already, with their invite accepted. Skip organization admins: they're workspace admins everywhere, and can't be given another role.

When a team is deleted, archive its workspace with `$workspaces->archive($id)`, from a queued job that takes the ID rather than the deleted model. Archiving can't be undone, and every API key created for the workspace is archived with it.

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

## Usage and cost

The organization's tokens and cost, for every app and key it has, come from the Usage and Cost Analytics API. Two commands sum them over the last days (31 at most), by `model`, `workspace`, `api_key`, `product` or `day`:

```bash
php artisan anthropic:usage --organization            # tokens, the last 30 days, by model
php artisan anthropic:usage --organization --by=day --days=7
php artisan anthropic:cost                              # US dollars, the last 30 days, by model
php artisan anthropic:cost --by=workspace
```

`Anthropic\Laravel\Notifications\UsageDigest` mails the same figures by model. `lastDays()` reads them when it's built, so schedule it:

```php
use Anthropic\Laravel\Notifications\UsageDigest;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Notification::route('mail', 'ops@example.com')->notify(UsageDigest::lastDays(7)))
    ->weeklyOn(1, '8:00');
```

Its figures are plain arrays, so a subclass that implements `ShouldQueue` queues it, and one whose `via()` adds `database` stores its `toArray()`; `lastDays()` builds the subclass you call it on. For anything else, read the API directly. It's in beta, and the client adds its beta header for you:

```php
use Anthropic\Laravel\Facades\Anthropic;

$rows = Anthropic::organization()->analytics()->cost()->iterate([
    'starting_at' => now()->utc()->subWeek()->startOfHour()->format('Y-m-d\TH:i:s\Z'),
    'group_by' => ['workspace_id'],
]);

foreach ($rows as $row) {
    $row->group->workspaceId; // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
    $row->cost->amount;       // '41280.000000', in cents: $412.80
}
```

The figures usually lag the usage by about 4 hours (up to a day) and can change until about a week after the month ends. `--by=day` covers the same whole UTC hours as the other views, so its first and last days are partial. The older `usageReport()` and `costReport()` calls still work, but the analytics API replaces them.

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

For every field and filter, see the [Admin API page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/organization) or Anthropic's [Admin API](https://platform.claude.com/docs/en/manage-claude/admin-api), [Workspaces](https://platform.claude.com/docs/en/manage-claude/workspaces) and [Usage and Cost Analytics API](https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api) guides.
