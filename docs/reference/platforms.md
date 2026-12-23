---
title: Cloud Platforms
weight: 7
---

To run Claude through Microsoft Foundry, Claude Platform on AWS, Amazon Bedrock or Google Cloud, add a connection with the platform's `driver`. The facade works the same on it: `Anthropic::connection('azure')->messages()->create([...])`.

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
    'bedrock' => [
        'driver' => 'bedrock-mantle',                    // Claude in Amazon Bedrock
        'api_key' => env('AWS_BEARER_TOKEN_BEDROCK'),
        'region' => env('ANTHROPIC_AWS_REGION'),
    ],
    'bedrock-invoke' => [
        'driver' => 'bedrock',                           // InvokeModel, with models the driver above lacks
        'api_key' => env('AWS_BEARER_TOKEN_BEDROCK'),
        'region' => env('ANTHROPIC_AWS_REGION'),
    ],
    'google' => [
        'driver' => 'google-cloud',                      // Anthropic managed
        'project' => env('ANTHROPIC_GOOGLE_CLOUD_PROJECT'),
        'workspace_id' => env('ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID'),
        'location' => env('ANTHROPIC_GOOGLE_CLOUD_LOCATION', 'global'),
    ],
    'vertex' => [
        'driver' => 'vertex',                            // Google managed
        'region' => env('CLOUD_ML_REGION', 'global'),
        'project' => env('GOOGLE_CLOUD_PROJECT'),
    ],
],
```

A platform's connection takes its credential, workspace and URL only from its own keys. It never inherits the top-level `api_key`, `auth_token`, `workspace_id`, `base_url`, `headers` or `fallback_models`, so your Anthropic key, or a gateway header set in `headers`, can't reach the platform's host. Timeouts, retries, betas, middleware, events and Telescope apply as on any connection, so a gateway credential your own `middleware` adds goes along too.

## AWS credentials

The `aws`, `bedrock-mantle` and `bedrock` connections take a key or token in `api_key`, or sign each request with AWS credentials when `api_key` is empty. Signing needs the [AWS SDK for PHP](https://github.com/aws/aws-sdk-php) (`composer require aws/aws-sdk-php`) and the connection's `region`:

```php
'bedrock' => [
    'driver' => 'bedrock-mantle',
    'region' => env('ANTHROPIC_AWS_REGION'),
    'aws_access_key_id' => env('ANTHROPIC_AWS_ACCESS_KEY_ID'),
    'aws_secret_access_key' => env('ANTHROPIC_AWS_SECRET_ACCESS_KEY'),
    // or 'aws_profile' => 'my-profile', an SSO profile or one in ~/.aws/credentials
],
```

With none of these keys, the SDK's default chain finds the credentials: an instance or container role, or `AWS_ACCESS_KEY_ID` in the process environment. Under `php artisan config:cache` your `.env` file isn't loaded, so pass keys from `.env` through the connection's keys as above rather than counting on the chain to find them. Temporary credentials expire within hours, and a cached config keeps the old ones, so for those use a profile or a role rather than `aws_session_token` from `.env`. Queue workers and Octane build the connection again for each job or request, so a role's credentials are fetched each time.

The `region` decides the host (the `bedrock` driver falls back to `us-east-1`). A `base_url` of your own replaces it: the root without `/v1` for `aws` and `bedrock-mantle` (`https://bedrock-mantle.us-east-1.api.aws/anthropic`) and the host alone for `bedrock`. Signing still needs the region beside one.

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

It has to be a class name: `php artisan config:cache` can't store a closure. A `google-cloud` or `vertex` connection without `token_provider` uses your application default credentials through the [`google/auth`](https://github.com/googleapis/google-auth-library-php) package (`composer require google/auth`), which refreshes the token on its own. Queue workers and Octane build the connection again for each job or request, though, so there it fetches a token each time; a `token_provider` with a cache saves those calls.

## What each platform serves

On Foundry a request's `model` is your deployment's name, and there's no Models API, Message Batches, Admin API or user profile endpoints, so `models()`, `batches()`, `Anthropic::batch()`, `organization()` and `userProfiles()` fail there, as [Managed Agents](../usage/managed-agents.md) do; a deployment hosted on Azure refuses Skills and Files too. On AWS every request carries the workspace, and `createActionUrl()` throws: `userProfiles()->createEnrollmentUrl($id)` gives the customer's link. Managed Agents work on AWS and on Google Cloud (Anthropic managed, without webhooks), on none of the other drivers. On that Google Cloud, `user_profiles`, `compliance/...` and `organizations/...` calls go to the organization's route on their own, and `withOptions(['workspace_id' => ...])` sends one call to another workspace.

Bedrock's model IDs carry the `anthropic.` prefix (`anthropic.claude-opus-5-5`), with a routing prefix before it on the `bedrock` driver (`global.anthropic.claude-opus-5-6`), which also serves models `bedrock-mantle` doesn't, such as Claude Fable 5.2. `bedrock-mantle` serves the Messages API without Batches, Models, Files or Skills, so `Anthropic::batch()` fails there. A `bedrock` connection never takes the top-level `api_version`, since Claude 4.6 and earlier refuse the newer ones there; set its own `api_version` for later models, which take `2026-10-21`. A `vertex` connection's `base_url` is Google's root with its `/v1` (`https://aiplatform.googleapis.com/v1`), and its `region` is `global`, `us` or `eu` for any model after Claude Sonnet 4.6, since single regions stop there. The `bedrock` and `vertex` drivers serve Messages and token counting only. Those two and `bedrock-mantle` don't thread messages: the tool runner goes on without a thread there, and a thread of your own needs `continueUnthreaded: true`. `anthropic:doctor` skips its API check on every platform without a Models API (Foundry, both Bedrock drivers and Vertex).

```php
$response = Anthropic::connection('azure')->messages()->create([
    'model' => 'claude-sonnet-5-6', // the Foundry deployment's name
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => 'Hello, Claude']],
]);

Log::info('Claude answered', [
    'request_id' => $response->meta()->requestId,
    'apim_request_id' => $response->meta()->custom->headers['apim-request-id'] ?? null, // Microsoft's support asks for both
]);
```

---

For each platform's details, see the [Cloud Platforms page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/reference/platforms) or Anthropic's pages on [Microsoft Foundry](https://platform.claude.com/docs/en/build-with-claude/claude-in-microsoft-foundry), [Claude Platform on AWS](https://platform.claude.com/docs/en/build-with-claude/claude-platform-on-aws), [Amazon Bedrock](https://platform.claude.com/docs/en/build-with-claude/claude-in-amazon-bedrock) and [Google Cloud](https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/overview).
