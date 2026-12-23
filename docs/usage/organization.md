---
title: Admin API
weight: 10
---

The Admin API manages your organization (its members, workspaces, invites, API keys, rate limits, service accounts, federation, customer-managed keys and compliance settings) and reports what it spends. Most of it takes an Admin API key, which starts with `sk-ant-admin` and which only an admin can create, in the Console. Service accounts and federation take an `org:admin` token instead (see [Service accounts](#service-accounts)). Put the key in `.env`:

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

The admin key goes only with these calls, and the default connection's `workspace_id` never goes with them, since the key belongs to the organization. They go where the default connection goes: with a `base_url` set, the admin key reaches that proxy or gateway too. laravel/ai's URL is never used for them. Without `admin_key`, `Anthropic::organization()` throws and names the variable to set.

The package's [events](../reference/configuration.md#events) and its Telescope entries hold these answers whole, members' emails and names and the keys' hints included. Think of who reads them before you store or forward them.

## Offboarding a member

A queued listener on an event of your own removes someone from the organization when they leave your company:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Responses\Organization\UserResponse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RemoveFromClaudeOrganization implements ShouldQueue
{
    public function handle(EmployeeLeft $event): void
    {
        $email = trim((string) $event->employee->email);

        // a null email is no filter at all: the list would be everyone
        if ($email === '') {
            throw new RuntimeException("Employee {$event->employee->id} has no email to look up.");
        }

        $members = Anthropic::organization()->users()->list(['email' => $email]);

        // jane@ finds jane+ops@ too: remove the exact address only
        $member = collect($members->data)
            ->first(fn (UserResponse $member): bool => strcasecmp($member->email, $email) === 0);

        if ($member !== null) {
            Anthropic::organization()->users()->remove($member->id);
        } elseif ($members->data !== []) {
            Log::warning('Only a variant of their email is in the Claude organization', [
                'employee' => $event->employee->id,
            ]);
        }
    }
}
```

Keep both checks when you adapt it. The API's email filter ignores case and matches variants of an address, and a filter that's `null` or an empty list isn't sent, so the answer holds members you didn't ask for.

The API can't remove a member with the admin role, nor anyone whose membership your identity provider manages (SCIM): the call fails, and the job with it. Change an admin's role in the Console first. Someone's personal keys stop working when they're removed. Workspace keys keep working, whoever created them, so deactivate the ones they knew with `apiKeys()->update($id, ['status' => 'inactive'])`.

Invites work the same way: `invites()->create(['email' => ..., 'role' => 'developer'])` when someone joins, `invites()->delete($id)` for one still pending. Someone who never accepted theirs isn't a member yet, so the listener above doesn't find them: delete the invite instead.

## A workspace per team

A workspace separates your own teams, with members, keys and limits of its own. An organization has at most 1,000 by default (the Default Workspace and archived ones don't count), and archiving one can't be undone, so don't make one per customer: for that, see [User Profiles](./user-profiles.md). A queued job gives a team a workspace of its own and keeps its ID in a nullable `anthropic_workspace_id` column. `ShouldQueueAfterCommit` waits for the transaction that created the team, so the worker finds it:

```php
use Anthropic\Exceptions\InternalServerException;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\LazyCollection;

class CreateTeamWorkspace implements ShouldBeUnique, ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(public Team $team) {}

    public function uniqueId(): string
    {
        return (string) $this->team->id;
    }

    public function handle(): void
    {
        if ($this->team->anthropic_workspace_id !== null) {
            return;
        }

        $workspaces = Anthropic::organization()->workspaces();
        // staging has a team 1 too, and the organization is one
        $tag = app()->environment().'-'.$this->team->id;

        // an earlier try may have made the workspace and lost the answer
        $id = LazyCollection::make(fn () => $workspaces->iterate(['limit' => 1000]))
            ->first(fn (WorkspaceResponse $workspace): bool => ($workspace->tags['team'] ?? null) === $tag)?->id;

        try {
            $id ??= $workspaces->create(['name' => $this->team->name, 'tags' => ['team' => $tag]])->id;
        } catch (InternalServerException $e) {
            if ($e->getErrorCode() !== 'workspace_created_incomplete') {
                throw $e;
            }

            // made, though not all as asked, so keep it: the message says what to do with it
            report($e);
            $id = $e->getErrorDetails()['workspace_id'];
        }

        $this->team->forceFill(['anthropic_workspace_id' => $id])->save();
    }
}
```

Nothing ties a second `create()` to the first, so the job looks for its own tag before it makes a workspace, and `ShouldBeUnique` keeps two workers from making one each. With `ANTHROPIC_MAX_RETRIES` set, the client itself sends a create that timed out again. Turn that off for this call with `Anthropic::connection('admin')->withOptions(['max_retries' => 0])->organization()`, on a connection that holds the admin key, like the one under [Customer-managed keys](#customer-managed-keys).

A 503 with the error code `workspace_created_incomplete` means the workspace exists but isn't quite as you asked. It may lack the tag, so the job keeps the ID from the error rather than try again. Neither the client nor [`ThrottlesAnthropic`](../reference/error-handling.md#retrying-failed-jobs) sends such a create twice.

Once the job has stored the ID, the members and rate-limit calls take it first:

```php
use Anthropic\Laravel\Facades\Anthropic;

$workspaces = Anthropic::organization()->workspaces();

$workspaces->members()->add($team->anthropic_workspace_id, [
    'user_id' => $userId, // the member's user_... ID, from users()->list(): compare the email as above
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

`workspaceId()` reads the key's `scope`, so it gives the Default Workspace's real ID too, and `null` for a key that works across workspaces. The list leaves out Admin API keys, the one this check runs on included, and an Admin API key may not ask for them, so note that key's own expiry somewhere else.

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

`Anthropic\Laravel\Notifications\UsageDigest` mails tokens and cost by model. `lastDays()` reads them when it's built, so schedule it:

```php
use Anthropic\Laravel\Notifications\UsageDigest;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Notification::route('mail', 'ops@example.com')->notify(UsageDigest::lastDays(7)))
    ->weeklyOn(1, '8:00')
    ->timezone('UTC');
```

The digest covers whole UTC days that ended at least 24 hours ago, because the data can be a day late: one sent on Monday at 8:00 UTC runs from Sunday to Saturday. Ask for as many days as your schedule has between two digests, and each day lands in exactly one of them. Keep the schedule in UTC, where no clock change skips a run or moves it to another day. Months differ in length, so a digest on the 1st of each month asks for `now('UTC')->subMonthNoOverflow()->daysInMonth` days. The mail names its first and last day.

Its figures are plain arrays, so a subclass that implements `ShouldQueue` queues it, and one whose `via()` adds `database` stores its `toArray()` when you notify a model (Laravel skips that channel for `Notification::route()`); `lastDays()` builds the subclass you call it on. For anything else, read the API directly. It's in beta, and the client adds its beta header for you:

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

The figures usually lag the usage by about 4 hours (up to a day) and can change later, so the commands, which read up to the current hour, run low on the last hours. `--by=day` covers the same whole UTC hours as the other views, so its first and last days are partial. Usage that has no model, such as code execution, is summed under `no model`, and the other views have `no workspace`, `no API key` and `no product`. Requests a Priority Tier commitment covers count as tokens but add no token cost, and the commitment's own fee isn't in the data. The older `usageReport()` and `costReport()` calls still work, but the analytics API replaces them.

## Service accounts

Service accounts are the identities that service account keys and workload identity federation tokens act as. Their endpoints, from either side (`serviceAccounts()` and `workspaces()->serviceAccounts()`), take an `org:admin` OAuth token, never an Admin API key, so `Anthropic::organization()` can't reach them. Name a connection whose credential renews itself (see [Credentials](../reference/credentials.md)):

```php
// config/anthropic.php
'connections' => [
    // a server: a federation rule with the org:admin scope, made in the Console, targeting an admin service account
    'org-admin' => [
        'federation' => [
            'rule_id' => env('ANTHROPIC_ORG_ADMIN_RULE_ID'),
            'organization_id' => env('ANTHROPIC_ORG_ADMIN_ORGANIZATION_ID'),
            'service_account_id' => env('ANTHROPIC_ORG_ADMIN_SERVICE_ACCOUNT_ID'),
            'identity_token_file' => env('ANTHROPIC_ORG_ADMIN_IDENTITY_TOKEN_FILE'),
        ],
        'workspace_id' => null, // name a wrkspc_ ID when the rule covers more than one workspace
    ],

    // your own machine, after `ant auth login --profile admin --scope "org:admin"` (a login without a workspace of its
    // own still takes ANTHROPIC_WORKSPACE_ID from the environment, which these endpoints ignore):
    // 'org-admin' => ['profile' => 'admin', 'workspace_id' => null],
],
```

Give the server an identity token of its own for this connection, not a second path to the one your app signs in with. A token with a `jti` claim is good for one exchange, so whichever connection used it first would leave the other refused until the file rotates. The variables have their own names because `ANTHROPIC_ORGANIZATION_ID` and `ANTHROPIC_IDENTITY_TOKEN_FILE` fill the default connection's `federation` block, and an app that runs on laravel/ai's key would then fail for want of a rule.

A token pasted into `auth_token` would stop working when it expires, and interactive ones are short-lived. A federated token acts as a service account, so some calls, such as creating an admin service account, need your own login.

```php
use Anthropic\Laravel\Facades\Anthropic;

$accounts = Anthropic::connection('org-admin')->organization()->serviceAccounts();

$deployer = $accounts->create(['name' => 'deploy-pipeline', 'description' => 'Deploy pipeline']);

$accounts->workspaces()->add($deployer->id, [
    'workspace_id' => $team->anthropic_workspace_id,
    'workspace_role' => 'workspace_developer',
]);
```

A name is lowercase letters, digits and hyphens. `$accounts->archive($id)` stops every key the account holds, and it's a 400 while a federation rule still targets the account: archive the rule first. After a 403 with the error code `api_key_requester_unconfirmed`, some of its keys still work, so send it again. Under `Anthropic::fake()`, these calls are recorded on the `org-admin` connection, which has to be in the config.

Federation issuers and rules take the same `org:admin` token, through the same connection: `federation()->issuers()`, `federation()->rules()`, and `rules()->workspaces()` for the workspaces a rule mints tokens in. Through the API you can only create or change rules scoped `workspace:developer` or `workspace:inference`, and can't change the issuer behind an `org:admin` rule: those take the Console. Archive a rule before the issuer or the service account it uses.

## Customer-managed keys

External keys need CMEK turned on for the organization, and take the admin key. `validate()` runs an encrypt and decrypt round trip that can take up to 30 seconds, as long as the default `request_timeout`, so the client could give up first. Give it more time on a connection holding the admin key, and call it from a queued job or a command rather than a web request:

```php
// config/anthropic.php
'connections' => [
    'admin' => ['api_key' => env('ANTHROPIC_ADMIN_KEY'), 'workspace_id' => null, 'request_timeout' => 60],
],
```

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Support\Facades\Log;

$keys = Anthropic::connection('admin')->organization()->externalKeys();

$key = $keys->create([
    'display_name' => 'prod-us-key',
    'geo' => 'us',
    'provider_config' => ['type' => 'aws', 'kms_arn' => config('services.anthropic.kms_arn')],
]);

$validation = $keys->validate($key->id);

if ($validation->status === 'success') {
    Anthropic::organization()->workspaces()->create(['name' => 'Regulated', 'external_key_id' => $key->id]);
} else {
    Log::warning('The external key failed validation', ['error' => $validation->error]);
}
```

Attaching is for good: the workspace can't drop or swap the key, and the key can't be deleted while any workspace uses it, archived ones included. Delete it in your KMS and Anthropic can't recover the data it protects. Claude Platform on AWS has no `validate()`: it checks the key when a workspace attaches it.

## Compliance settings

The compliance settings take the admin key:

```php
Anthropic::organization()->complianceSettings()->retrieve()->state->type; // 'enabled' or 'disabled'
```

## Other endpoints and API versions

`Anthropic::organization()` covers the endpoints above, service accounts and federation aside. For an Admin endpoint the package has no method for yet, or to read with API version `2026-10-21` (which drops a key's top-level `workspace_id` and a rate limit's `group_type`), use a connection holding the admin key, such as the `admin` one under [Customer-managed keys](#customer-managed-keys). It has `request()` and `withOptions()` like any other:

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

$employee = Employee::factory()->create(['email' => 'jane@example.com']);

(new RemoveFromClaudeOrganization)->handle(new EmployeeLeft($employee));

$fake->assertSentOn('organization', Users::class, 2);
```

Calls through `Anthropic::connection('admin')` are recorded on `admin`. A faked `validate()` answers the API reference's example, `failure`, unless you queue `ExternalKeyValidationResponse::fake(['status' => 'success', 'error' => null])`, and a faked service account is an archived `admin`.

---

For every field and filter, see the [Admin API page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/organization) or Anthropic's [Admin API](https://platform.claude.com/docs/en/manage-claude/admin-api), [Workspaces](https://platform.claude.com/docs/en/manage-claude/workspaces), [Usage and Cost Analytics API](https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api), [WIF Admin API](https://platform.claude.com/docs/en/manage-claude/wif-admin-api) and [CMEK Admin API](https://platform.claude.com/docs/en/manage-claude/cmek-admin-api) guides.
