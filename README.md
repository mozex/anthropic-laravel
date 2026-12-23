[![Anthropic Laravel](https://raw.githubusercontent.com/mozex/anthropic-laravel/main/art/banner.png)](https://mozex.dev/docs/anthropic-laravel)

# Anthropic Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/mozex/anthropic-laravel.svg?style=flat-square)](https://packagist.org/packages/mozex/anthropic-laravel)
[![GitHub Checks Workflow Status](https://img.shields.io/github/actions/workflow/status/mozex/anthropic-laravel/checks.yml?branch=main&label=checks&style=flat-square)](https://github.com/mozex/anthropic-laravel/actions/workflows/checks.yml)
[![Docs](https://img.shields.io/badge/docs-mozex.dev-10B981?style=flat-square)](https://mozex.dev/docs/anthropic-laravel/v1)
[![License](https://img.shields.io/github/license/mozex/anthropic-laravel.svg?style=flat-square)](https://packagist.org/packages/mozex/anthropic-laravel)
[![Total Downloads](https://img.shields.io/packagist/dt/mozex/anthropic-laravel.svg?style=flat-square)](https://packagist.org/packages/mozex/anthropic-laravel)

The Claude companion for Laravel. It puts the [Anthropic API](https://platform.claude.com/docs/en/about-claude/models/overview) behind an `Anthropic::` facade, the Claude-specific parts a provider-neutral package leaves out included: Message Batches, token counting, the rate-limit headers on every response, and refusal fallback with its fallback credit. Named connections, per-tenant keys, events for every request and one `Anthropic::fake()` for all of them come with it. It runs on [Anthropic PHP](https://github.com/mozex/anthropic-php), the community-maintained PHP SDK, and sits beside [laravel/ai](https://github.com/laravel/ai) without getting in its way.

> **[Read the full documentation at mozex.dev](https://mozex.dev/docs/anthropic-laravel/v1)**: searchable docs, version requirements, detailed changelog, and more.

> **Not using Laravel?** Use the framework-agnostic [Anthropic PHP](https://github.com/mozex/anthropic-php) package directly.

## Table of Contents

- [Introduction](https://mozex.dev/docs/anthropic-laravel/v1)
- Usage
  - [Messages](https://mozex.dev/docs/anthropic-laravel/v1/usage/messages)
  - [Streaming](https://mozex.dev/docs/anthropic-laravel/v1/usage/streaming)
  - [Message Threads](https://mozex.dev/docs/anthropic-laravel/v1/usage/threads)
  - [Resumable Messages](https://mozex.dev/docs/anthropic-laravel/v1/usage/resumption)
  - [Stored Conversations](https://mozex.dev/docs/anthropic-laravel/v1/usage/conversations)
  - [Tool Use](https://mozex.dev/docs/anthropic-laravel/v1/usage/tool-use)
  - [Async Tools](https://mozex.dev/docs/anthropic-laravel/v1/usage/async-tools)
  - [Structured Output](https://mozex.dev/docs/anthropic-laravel/v1/usage/structured-output)
  - [Thinking](https://mozex.dev/docs/anthropic-laravel/v1/usage/thinking)
  - [Server Tools](https://mozex.dev/docs/anthropic-laravel/v1/usage/server-tools)
  - [Citations](https://mozex.dev/docs/anthropic-laravel/v1/usage/citations)
  - [Token Counting](https://mozex.dev/docs/anthropic-laravel/v1/usage/token-counting)
  - [Models](https://mozex.dev/docs/anthropic-laravel/v1/usage/models)
  - [Batches](https://mozex.dev/docs/anthropic-laravel/v1/usage/batches)
  - [Files](https://mozex.dev/docs/anthropic-laravel/v1/usage/files)
  - [Skills](https://mozex.dev/docs/anthropic-laravel/v1/usage/skills)
  - [User Profiles](https://mozex.dev/docs/anthropic-laravel/v1/usage/user-profiles)
  - [Managed Agents](https://mozex.dev/docs/anthropic-laravel/v1/usage/managed-agents)
  - [Webhooks](https://mozex.dev/docs/anthropic-laravel/v1/usage/webhooks)
  - [Admin API](https://mozex.dev/docs/anthropic-laravel/v1/usage/organization)
  - [Completions](https://mozex.dev/docs/anthropic-laravel/v1/usage/completions)
  - [Raw Requests](https://mozex.dev/docs/anthropic-laravel/v1/usage/raw-requests)
  - [Usage Ledger](https://mozex.dev/docs/anthropic-laravel/v1/usage/usage-ledger)
  - [Token Budgets](https://mozex.dev/docs/anthropic-laravel/v1/usage/token-budgets)
- Reference
  - [Configuration](https://mozex.dev/docs/anthropic-laravel/v1/reference/configuration)
  - [Error Handling](https://mozex.dev/docs/anthropic-laravel/v1/reference/error-handling)
  - [Meta Information](https://mozex.dev/docs/anthropic-laravel/v1/reference/meta-information)
  - [Testing](https://mozex.dev/docs/anthropic-laravel/v1/reference/testing)
  - [Using alongside laravel/ai](https://mozex.dev/docs/anthropic-laravel/v1/reference/laravel-ai)
  - [Diagnostics](https://mozex.dev/docs/anthropic-laravel/v1/reference/diagnostics)
  - [Cloud Platforms](https://mozex.dev/docs/anthropic-laravel/v1/reference/platforms)
  - [Credentials](https://mozex.dev/docs/anthropic-laravel/v1/reference/credentials)

## Support This Project

I maintain this package along with [several other open-source PHP packages](https://mozex.dev/docs) used by thousands of developers every day.

If my packages save you time or help your business, consider supporting my work. Your support lets me keep these packages updated, respond to issues quickly, and ship new features.

[![Sponsor on GitHub](https://img.shields.io/badge/Sponsor_on_GitHub-EA4AAA?style=for-the-badge&logo=githubsponsors&logoColor=white)](https://github.com/sponsors/mozex) [![Buy me a coffee](https://img.shields.io/badge/Buy_me_a_coffee-FFDD00?style=for-the-badge&logo=buymeacoffee&logoColor=black)](https://buymeacoffee.com/mozex)

Business sponsors get logo placement in package READMEs. [**See sponsorship tiers →**](https://github.com/sponsors/mozex)

## Why This Package

**`Anthropic::` Facade for everything.** `Anthropic::messages()`, `Anthropic::models()`, `Anthropic::batches()`, `Anthropic::files()`, `Anthropic::skills()`, `Anthropic::userProfiles()`, `Anthropic::agents()`, `Anthropic::environments()`, `Anthropic::sessions()`, and the deprecated `Anthropic::completions()`. No client instantiation, no factory setup. The service provider handles it.

**`Anthropic::fake()` in your tests.** Swap the real client with a fake, queue responses, and assert exactly which requests were sent. Pairs with Laravel's existing testing idioms like `Event::fake()` and `Queue::fake()`. [See the testing docs →](https://mozex.dev/docs/anthropic-laravel/v1/reference/testing)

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

Anthropic::assertSent(Messages::class, function (string $method, array $parameters) {
    return $parameters['model'] === 'claude-sonnet-5-6';
});
```

**Batches the Laravel way.** `Anthropic::batch($requests)->then(fn ($batch) => ...)->dispatch()` sends a Message Batch at half the price and queues a job that polls it until it ends, then hands each result to a `BatchResultReceived` listener and runs your callback. [See batches →](https://mozex.dev/docs/anthropic-laravel/v1/usage/batches)

**Named connections and tenant keys.** `Anthropic::connection('support')` gives a client of its own settings, `Anthropic::withApiKey($tenant->anthropic_key)` one for a key known only at runtime, and `Anthropic::organization()` the Admin API, with the admin key. [See connections →](https://mozex.dev/docs/anthropic-laravel/v1/reference/configuration#connections)

**Your logs, Telescope and Nightwatch see the calls.** Every request dispatches events without a credential in them, a logged API error carries its request ID, Context can carry the IDs into every log line, Telescope can record tagged entries, and Nightwatch picks the calls up on its own. [See the configuration docs →](https://mozex.dev/docs/anthropic-laravel/v1/reference/configuration#context)

**Conversations in your database.** `$user->startClaudeConversation([...])->send('Hello')` stores every turn as the exact JSON the API takes back, so thinking signatures, tool calls and compaction replay as they came, and a lock keeps two requests from interleaving their turns. [See stored conversations →](https://mozex.dev/docs/anthropic-laravel/v1/usage/conversations)

**A usage ledger of your own.** With `ANTHROPIC_LEDGER=true`, every billed call, stream and batch result writes its tokens to a table, billed to who `Anthropic::for($user, feature: 'summaries')` named, and `php artisan anthropic:usage` sums it by model, feature, user or day. `Anthropic::budget('user:'.$id)->perDay(200_000)->enforce()` (or the `anthropic.budget` route middleware) caps the tokens each user spends, refusing calls before they're sent. [See the usage ledger →](https://mozex.dev/docs/anthropic-laravel/v1/usage/usage-ledger) [See token budgets →](https://mozex.dev/docs/anthropic-laravel/v1/usage/token-budgets)

**Queued jobs that know Claude's errors.** `ThrottlesAnthropic` job middleware fails a job on the monthly spend cap (with a `SpendCapReached` event) and on errors a retry can't fix, releases it on rate limits and overloads for as long as the API asks, and holds back every job of the same model key meanwhile. [See retries →](https://mozex.dev/docs/anthropic-laravel/v1/reference/error-handling#retrying-failed-jobs)

**`php artisan anthropic:doctor`.** Checks the key, one API call that spends no tokens, your queues' `retry_after` against the longest call, and your fallback models' lifecycle, and exits non-zero on a failure so CI can run it. [See diagnostics →](https://mozex.dev/docs/anthropic-laravel/v1/reference/diagnostics)

**One artisan command to set up.** `php artisan anthropic:install` publishes the config file and adds `ANTHROPIC_API_KEY=` to your `.env`, with the optional variables commented out. You're ready to go.

**Forward-compatible.** Parameters pass through to the API as-is. When Anthropic ships a new feature, it works in your code the same day. No waiting for a package update.

**Full Anthropic API coverage.** Messages, streaming, tool use, extended thinking, web search, code execution, citations, token counting, and batch processing. Every feature the API supports is available through the Facade.

## Installation

> **Requires [PHP 8.2+](https://php.net/releases/)** - see [all version requirements](https://mozex.dev/docs/anthropic-laravel/v1/requirements)

```bash
composer require mozex/anthropic-laravel
```

Run the install command:

```bash
php artisan anthropic:install
```

This publishes `config/anthropic.php` and adds `ANTHROPIC_API_KEY=` to your `.env`, plus the optional settings, commented out. Set your key from the [Anthropic Console](https://platform.claude.com/settings/keys):

```env
ANTHROPIC_API_KEY=sk-ant-...
```

## Quick Start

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

### Streaming

Stream the reply straight to the browser, for `useEventStream` from `@laravel/stream-react`, `-vue` or `-svelte` (pass it `glue: ''`, since it joins the parts with a space by default):

```php
Route::get('/chat', fn () => Anthropic::messages()->createStreamed([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => 'Tell me a short story.'],
    ],
])->toEventStream());
```

`toTextStream()` serves `useStream`, and `toVercelStream()` the AI SDK's `useChat`. From a queued job, `broadcastTo($channel)` sends the text over Reverb or Pusher, and a Livewire component gets `InteractsWithClaudeStreams`. In PHP, `$stream->text()` yields the text deltas and `$stream->finalMessage()` returns the whole response.

### Tool Use

Give Claude tools to call, execute them in your code, send results back:

```php
$response = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => [
        [
            'name' => 'get_weather',
            'description' => 'Get the current weather in a given location',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'location' => ['type' => 'string'],
                ],
                'required' => ['location'],
            ],
        ],
    ],
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather in San Francisco?'],
    ],
]);

$response->content[1]->name;              // 'get_weather'
$response->content[1]->input['location']; // 'San Francisco'
```

Or write the tool as a class (`php artisan make:anthropic-tool GetWeather`), and `Anthropic::tool(GetWeather::class)` gives its definition and answers its calls.

### Extended Thinking

Let Claude reason through complex problems before answering:

```php
$response = Anthropic::messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 16000,
    'thinking' => ['type' => 'adaptive', 'display' => 'summarized'],
    'messages' => [
        ['role' => 'user', 'content' => 'What is the GCD of 1071 and 462?'],
    ],
]);

$response->content[0]->thinking; // 'Using the Euclidean algorithm...'
$response->content[1]->text;     // 'The GCD of 1071 and 462 is 21.'
```

The [full documentation](https://mozex.dev/docs/anthropic-laravel/v1) covers every feature: [vision and images](https://mozex.dev/docs/anthropic-laravel/v1/usage/messages), [web search and code execution](https://mozex.dev/docs/anthropic-laravel/v1/usage/server-tools), [document citations](https://mozex.dev/docs/anthropic-laravel/v1/usage/citations), [batch processing](https://mozex.dev/docs/anthropic-laravel/v1/usage/batches), [error handling](https://mozex.dev/docs/anthropic-laravel/v1/reference/error-handling), [testing](https://mozex.dev/docs/anthropic-laravel/v1/reference/testing), and [more](https://mozex.dev/docs/anthropic-laravel/v1).

## Resources

Visit the [documentation site](https://mozex.dev/docs/anthropic-laravel/v1) for searchable docs auto-updated from this repository.

- **[AI Integration](https://mozex.dev/docs/anthropic-laravel/v1/ai-integration)**: Use this package with AI coding assistants via Context7 and Laravel Boost
- **[Requirements](https://mozex.dev/docs/anthropic-laravel/v1/requirements)**: PHP, Laravel, and dependency versions
- **[Changelog](https://mozex.dev/docs/anthropic-laravel/v1/changelog)**: Release history with linked pull requests and diffs
- **[Contributing](https://mozex.dev/docs/anthropic-laravel/v1/contributing)**: Development setup, code quality, and PR guidelines
- **[Questions & Issues](https://mozex.dev/docs/anthropic-laravel/v1/questions-and-issues)**: Bug reports, feature requests, and help
- **[Security](mailto:hello@mozex.dev)**: Report vulnerabilities directly via email

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
