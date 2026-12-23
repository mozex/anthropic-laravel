---
title: Introduction
weight: 0
---

Anthropic Laravel is the Claude companion for Laravel. It puts the [Anthropic API](https://platform.claude.com/docs/en/about-claude/models/overview) behind an `Anthropic::` facade, the Claude-specific parts a provider-neutral package leaves out included: Message Batches, token counting, the rate-limit headers on every response, and refusal fallback with its fallback credit. It runs on [Anthropic PHP](https://mozex.dev/docs/anthropic-php/v1), the community-maintained PHP SDK, and sits beside [laravel/ai](./reference/laravel-ai.md) without getting in its way.

Under the hood, every request is handled by the underlying PHP package, so you get full access to every Anthropic API feature (messages, streaming, tool use, extended thinking, web search, code execution, citations, token counting, batches, files, skills, user profiles and Managed Agents) without the framework-agnostic boilerplate.

> **Not using Laravel?** Use the framework-agnostic [Anthropic PHP](https://github.com/mozex/anthropic-php) package directly.

## Why this package

**One Facade for everything.** `Anthropic::messages()`, `Anthropic::models()`, `Anthropic::batches()`, `Anthropic::files()`, `Anthropic::skills()`, `Anthropic::userProfiles()`, `Anthropic::agents()`, `Anthropic::environments()`, `Anthropic::sessions()`, and the deprecated `Anthropic::completions()`. No factory setup, no client instantiation. The service provider handles it.

**Publishable config with env support.** Run `php artisan anthropic:install` once and you've got a `config/anthropic.php` file, an `ANTHROPIC_API_KEY` entry in `.env` (plus the optional settings, commented out), and you're ready to go.

**`Anthropic::fake()` in your tests.** Swap the real client with a fake one, queue responses, and assert exactly which requests were sent. This pairs with Laravel's existing testing idioms (`Event::fake()`, `Queue::fake()`) so your test code stays consistent.

**Batches the Laravel way.** `Anthropic::batch($requests)->then(...)->dispatch()` sends a Message Batch at half the price and queues a job that polls it until it ends, with an event per result. See [Batches](./usage/batches.md).

**Connections, tenants and the Admin API.** Name connections in the config and reach them with `Anthropic::connection()`, build a client for a tenant's key with `Anthropic::withApiKey()`, and use `Anthropic::organization()` for the Admin API. One `Anthropic::fake()` answers all of them. See [Configuration](./reference/configuration.md#connections).

**Built for production.** Events for every request, request IDs in your logs and error tracker, optional Context, Telescope and Nightwatch recording, and `php artisan anthropic:doctor` to catch a queue that would run a Claude call twice. See [Diagnostics](./reference/diagnostics.md).

**Same-day support for new API features.** Parameters pass through to the API as-is. New content block types, new thinking modes, new tool versions all work the day Anthropic ships them. You don't wait for a package update.

## Installation

> **Requires [PHP 8.2+](https://www.php.net/releases/)** - see [all version requirements](https://mozex.dev/docs/anthropic-laravel/v1/requirements)

Install via Composer:

```bash
composer require mozex/anthropic-laravel
```

Run the install command:

```bash
php artisan anthropic:install
```

This publishes `config/anthropic.php` to your project and adds `ANTHROPIC_API_KEY=` to your `.env` file, with the optional settings commented out. Fill in your key from the [Anthropic Console](https://platform.claude.com/settings/keys):

```env
ANTHROPIC_API_KEY=sk-ant-...
```

That's the whole setup. The service provider registers the client as a singleton in the container, so you can start using the Facade right away.

## Quick start

Use the `Anthropic` Facade anywhere in your app:

```php
use Anthropic\Laravel\Facades\Anthropic;

$response = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => 'Hello!'],
    ],
]);

echo collect($response->content)->firstWhere('type', 'text')?->text; // Hello! How can I assist you today?
```

The response is a typed, readonly object with properties for the message ID, model, content blocks, token usage, and stop reason:

```php
$response->id;                  // 'msg_01BSy0WCV7QR2adFBauynAX7'
$response->model;               // 'claude-sonnet-5-6'
$response->stop_reason;         // 'end_turn'
$response->usage->inputTokens;  // 10
$response->usage->outputTokens; // 19
```

## Configuration

For most apps, the two env vars are enough:

```env
ANTHROPIC_API_KEY=sk-ant-...
ANTHROPIC_REQUEST_TIMEOUT=30
```

The request timeout defaults to 30 seconds. For long-running requests (large context windows, extended thinking, code execution), bump it up. See [Configuration](./reference/configuration.md) for details.

## Testing

In your tests, swap the real client with a fake using `Anthropic::fake()`:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;

Anthropic::fake([
    CreateResponse::fake([
        'content' => [['type' => 'text', 'text' => 'Paris is the capital of France.']],
    ]),
]);

// Run your code...
$this->post('/ask', ['question' => 'What is the capital of France?']);

// Then assert what was sent
Anthropic::assertSent(Messages::class, function (string $method, array $parameters): bool {
    return $method === 'create' && $parameters['model'] === 'claude-sonnet-5-6';
});
```

See [Testing](./reference/testing.md) for the full set of fake patterns and assertions.

## What's covered

**Usage** covers all API operations:

- [Messages](./usage/messages.md): Send messages and read responses
- [Streaming](./usage/streaming.md): Stream responses token by token, straight to the browser
- [Message Threads](./usage/threads.md): Conversations the API keeps, so each turn sends only its new messages
- [Resumable Messages](./usage/resumption.md): Long answers that go on where they stopped, with one `.env` line
- [Stored Conversations](./usage/conversations.md): Conversations kept in your database, every block replayed as it came
- [Tool Use](./usage/tool-use.md): Give Claude custom functions to call, defined from tool classes and closures or listed by an MCP server
- [Async Tools](./usage/async-tools.md): Slow tools in queued jobs, their results sent to Claude when they're there
- [Structured Output](./usage/structured-output.md): JSON answers that match a class, a JsonSchema type or your validation rules
- [Thinking](./usage/thinking.md): Adaptive and extended thinking for complex reasoning
- [Server Tools](./usage/server-tools.md): Web search and sandboxed code execution
- [Citations](./usage/citations.md): Source citations from documents and web search
- [Token Counting](./usage/token-counting.md): Count tokens before sending
- [Models](./usage/models.md): List and inspect available models
- [Batches](./usage/batches.md): Process large volumes of requests asynchronously
- [Usage Ledger](./usage/usage-ledger.md): Record every call's tokens, billed to a user, team or feature
- [Token Budgets](./usage/token-budgets.md): Cap the tokens a user or team spends, refusing calls before they're sent
- [Files](./usage/files.md): Upload documents once, reference them by `file_id` in later requests
- [Skills](./usage/skills.md): Push your skills from a directory or a disk with `anthropic:skills:push`
- [User Profiles](./usage/user-profiles.md): Attribute requests to your customers, so a restriction stays with one of them
- [Managed Agents](./usage/managed-agents.md): Long tasks Anthropic runs in a sandbox, their results picked up from a webhook
- [Webhooks](./usage/webhooks.md): `Route::anthropicWebhooks()` verifies each delivery and dispatches `WebhookReceived`
- [Admin API](./usage/organization.md): Your organization's members, workspaces, invites, API keys, rate limits, service accounts, federation, encryption keys and compliance settings, and what it spends
- [Completions](./usage/completions.md): The deprecated Text Completions API
- [Raw Requests](./usage/raw-requests.md): Call an endpoint the package has no method for yet

**Reference** covers cross-cutting concerns:

- [Configuration](./reference/configuration.md): Config file, env vars, timeouts, container binding
- [Error Handling](./reference/error-handling.md): Exception types and catching them in Laravel
- [Meta Information](./reference/meta-information.md): Rate limits, request IDs, token limits
- [Testing](./reference/testing.md): `Anthropic::fake()`, mock responses, and assertions
- [Using alongside laravel/ai](./reference/laravel-ai.md): One key for both, and what to reach for where
- [Diagnostics](./reference/diagnostics.md): `anthropic:doctor`, the `about` section, and a health check that never calls the API
- [Cloud Platforms](./reference/platforms.md): Connections to Microsoft Foundry, Claude Platform on AWS, Amazon Bedrock and Google Cloud
- [Credentials](./reference/credentials.md): Workload identity federation and profiles in place of an API key
