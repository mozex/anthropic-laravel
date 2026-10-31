---
title: Cloud Platforms
weight: 7
---

To run Claude through Microsoft Foundry, Claude Platform on AWS or Google Cloud, add a connection with the platform's `driver`. The facade works the same on it: `Anthropic::connection('azure')->messages()->create([...])`.

```php
// config/anthropic.php
'connections' => [
    'azure' => [
        'driver' => 'foundry',
        'api_key' => env('ANTHROPIC_FOUNDRY_API_KEY'),   // or 'token_provider' => an Entra ID token class
        'resource' => env('ANTHROPIC_FOUNDRY_RESOURCE'), // or 'base_url'
    ],
    'aws' => [
        'driver' => 'aws',
        'api_key' => env('ANTHROPIC_AWS_API_KEY'),
        'workspace_id' => env('ANTHROPIC_AWS_WORKSPACE_ID'),
        'region' => env('ANTHROPIC_AWS_REGION'),
    ],
    'google' => [
        'driver' => 'google-cloud',
        'project' => env('ANTHROPIC_GOOGLE_CLOUD_PROJECT'),
        'workspace_id' => env('ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID'),
        'location' => env('ANTHROPIC_GOOGLE_CLOUD_LOCATION', 'global'),
    ],
],
```

A platform's connection takes its credential, workspace and URL only from its own keys. It never inherits the top-level `api_key`, `auth_token`, `workspace_id`, `base_url`, `headers` or `fallback_models`, so your Anthropic key, or a gateway header set in `headers`, can't reach the platform's host. Timeouts, retries, betas, middleware, events and Telescope apply as on any connection, so a gateway credential your own `middleware` adds goes along too.

## Tokens that expire

Google access tokens and Microsoft Entra ID tokens last about an hour, so a fixed token in `.env` stops working. Point `token_provider` at an invokable class instead. The container builds it, and the client calls it for every request and every retry, so cache the token inside it, for a little less than the time the token has left:

```php
namespace App\Anthropic;

use Illuminate\Support\Facades\Cache;

class GoogleToken
{
    public function __invoke(): string
    {
        return Cache::get('anthropic.google-token') ?? $this->fresh();
    }

    private function fresh(): string
    {
        // your own token source: a workload identity, a secrets manager, a service of yours
        ['access_token' => $token, 'expires_in' => $seconds] = app(GoogleTokenSource::class)->fetch();

        Cache::put('anthropic.google-token', $token, now()->addSeconds($seconds - 300));

        return $token;
    }
}
```

```php
'google' => [
    'driver' => 'google-cloud',
    // ...
    'token_provider' => \App\Anthropic\GoogleToken::class,
],
```

It has to be a class name: `php artisan config:cache` can't store a closure. A `google-cloud` connection without `token_provider` uses your application default credentials through the [`google/auth`](https://github.com/googleapis/google-auth-library-php) package (`composer require google/auth`), which refreshes the token on its own. Queue workers and Octane build the connection again for each job or request, though, so there it fetches a token each time; a `token_provider` with a cache saves those calls.

## What each platform serves

On Foundry a request's `model` is your deployment's name, and there's no Models API and no Message Batches, so `models()`, `batches()` and `Anthropic::batch()` fail there; `anthropic:doctor` skips its API check on a Foundry connection for the same reason. On AWS every request carries the workspace, and user profile action URLs aren't served. On Google Cloud, `user_profiles` and `organizations/...` calls go to the organization's route on their own, and `withOptions(['workspace_id' => ...])` sends one call to another workspace.

```php
$response = Anthropic::connection('azure')->messages()->create([
    'model' => 'claude-opus-5-5', // the Foundry deployment's name
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => 'Hello, Claude']],
]);

Log::info('Claude answered', [
    'request_id' => $response->meta()->requestId,
    'apim_request_id' => $response->meta()->custom->headers['apim-request-id'] ?? null, // Microsoft's support asks for both
]);
```

---

For each platform's details, see the [Cloud Platforms page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/reference/platforms) or Anthropic's pages on [Microsoft Foundry](https://platform.claude.com/docs/en/build-with-claude/claude-in-microsoft-foundry), [Claude Platform on AWS](https://platform.claude.com/docs/en/build-with-claude/claude-platform-on-aws) and [Google Cloud](https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/anthropic-managed).
