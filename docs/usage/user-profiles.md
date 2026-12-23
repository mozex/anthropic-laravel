---
title: User Profiles
weight: 10
---

If your app sends requests for its own customers, a user profile tells Anthropic which customer each request is for, so a restriction or a ban can apply to that customer instead of your whole organization. Create one profile per customer when they sign up, keep its ID on their record, and send it with their requests.

## Creating a profile at sign-up

A queued listener on `Registered` keeps the API call out of the sign-up request:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Queue\ShouldQueue;

class CreateClaudeProfile implements ShouldQueue
{
    public function handle(Registered $event): void
    {
        $user = $event->user;

        // a retried job would otherwise create a second profile
        if ($user->anthropic_profile_id !== null) {
            return;
        }

        $profile = Anthropic::userProfiles()->create([
            'name' => $user->name,
            'external_user_details' => [
                'reference_id' => (string) $user->id,
                'onboarded_at' => $user->created_at->toIso8601ZuluString(),
            ],
        ]);

        $user->forceFill(['anthropic_profile_id' => $profile->id])->save();
    }
}
```

Every `create()` makes a new profile, so create it once. For a company you resell API access to, create one profile for the company with `'access_type' => 'passthrough'`.

## Attributing requests

Send the stored ID through `withOptions()`; it goes out as the `anthropic-user-profile-id` header, or in the body on the two Amazon Bedrock drivers, since Bedrock ignores the header:

```php
$response = Anthropic::withOptions(['user_profile_id' => $request->user()->anthropic_profile_id])
    ->messages()
    ->create([
        'model' => 'claude-opus-5-6',
        'max_tokens' => 1024,
        'messages' => [['role' => 'user', 'content' => $request->input('message')]],
    ]);
```

It works the same way on token counting and on batches, where it covers every request in the batch. The ID can't be null: a user who signed up before you added profiles, or whose queued listener hasn't run yet, needs a profile before this call, or the option left out.

## Reacting to restrictions

`retrieve()` reports what Anthropic has open on the customer. A scheduled command can pull the restricted ones and flag them in your app; a filtered page can be short and still have a next one, so walk it with `iterate()`:

```php
foreach (Anthropic::userProfiles()->iterate(['enforcement_status' => ['restricted', 'banned']]) as $profile) {
    User::where('anthropic_profile_id', $profile->id)->update(['claude_restricted' => true]);

    Log::warning('Claude restricted a customer', [
        'profile' => $profile->id,
        'status' => $profile->enforcementStatus,
        'reasons' => array_map(fn ($action) => $action->reason, $profile->enforcementActions ?? []),
    ]);
}
```

On [Claude Platform on AWS](../reference/platforms.md) these fields can read `unrestricted` while a restriction or a ban is open, so don't rely on them there.

`update()` changes a profile (`metadata` merges, and a value in `external_user_details` can't be cleared), `delete()` removes it, and `createActionUrl($id, ['action' => ['type' => 'enroll_end_user']])` gives a short-lived URL to send the customer to enroll in a program (`createEnrollmentUrl($id)` on Claude Platform on AWS, which has no action URLs).

Under `Anthropic::fake()`, the calls are recorded under `Anthropic\Resources\UserProfiles`.

---

For every field and the enforcement rules, see the [User Profiles page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/user-profiles) or the [user profiles guide](https://platform.claude.com/docs/en/manage-claude/user-profiles) on the Anthropic docs.
