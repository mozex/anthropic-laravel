---
name: anthropic-laravel
description: Use when writing Laravel code that calls the Claude API through `mozex/anthropic-laravel` or `mozex/anthropic-php` for messages, streaming, tool use (computer and browser toolsets, MCP), structured output (`structured()`), extended thinking, web search, code execution, citations, and the Claude-only work laravel/ai leaves out (Message Batches, token counting, Files and Skills from Storage disks, user profiles, webhooks, rate-limit headers, refusal fallback, Managed Agents, the Admin and usage reports), with named connections or per-tenant keys. Trigger on the `Anthropic` facade, `anthropic-laravel`, `Anthropic::messages()`, `batches()`, `models()`, `files()`, `skills()`, `userProfiles()`, `request()` or `fake()`, `CreateResponse`, `ErrorException`, or any Claude/Anthropic API work in a Laravel app (controllers, queued jobs, Livewire components), including wiring chat or streaming into an app, pushing skills, receiving webhooks, attributing requests to end customers, and testing code that calls the API.
---

# Anthropic Laravel

A Laravel wrapper around the `mozex/anthropic-php` SDK. It adds a Facade, a publishable config, an install command, and a testing fake that replaces the client on the Facade and in the container. Every real call is handed off to the PHP client, so the response DTOs, content block shapes, and streaming events below come straight from the underlying SDK.

## Quick reference

This skill covers the Laravel integration plus the common paths through the SDK. For depth on any specific topic, fetch on demand rather than guessing.

**Preferred: Context7** (when MCP or CLI is configured)

- Laravel wrapper docs: library ID `/mozex/anthropic-laravel`
- Underlying PHP SDK docs: library ID `/mozex/anthropic-php`

**Fallback: direct URL fetch** (when Context7 isn't installed)

The docs site serves AI-friendly markdown for every page. Start at the introduction URL; it returns a markdown table of contents listing every page with its full URL, so one fetch tells you what's available without needing to know the page paths upfront.

- Laravel introduction (with TOC): https://mozex.dev/docs/anthropic-laravel/v1
- PHP SDK introduction (with TOC): https://mozex.dev/docs/anthropic-php/v1
- Anthropic API reference: https://platform.claude.com/docs/en/api

Good things to fetch rather than guess: the full list of content block types, every capability flag on a model, all server tool result block variants, the complete HTTP error status table, every response fake class, the exact shape of obscure streaming delta types. Those are stable reference material where a wrong guess will produce subtle bugs.

## Setup

```bash
composer require mozex/anthropic-laravel
php artisan anthropic:install
```

The install command publishes `config/anthropic.php` and adds `ANTHROPIC_API_KEY=` to `.env` and `.env.example`, with the optional variables commented out. The keys:

```php
return [
    'api_key' => env('ANTHROPIC_API_KEY'),
    'auth_token' => env('ANTHROPIC_AUTH_TOKEN'),
    'workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
    'request_timeout' => env('ANTHROPIC_REQUEST_TIMEOUT', 30),
    'connect_timeout' => env('ANTHROPIC_CONNECT_TIMEOUT'),
    'max_retries' => env('ANTHROPIC_MAX_RETRIES', 0),
    'max_resumes' => env('ANTHROPIC_MAX_RESUMES', 0), // finishes turns cut at max_tokens; not with fallback_models
    'middleware' => [], // client middleware class names, e.g. Anthropic\Middleware\OpenTelemetryMiddleware
    'fallback_models' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ANTHROPIC_FALLBACK_MODELS', ''))
    ))),
    'http' => [
        'middleware' => [],
        'laravel_client' => (bool) env('ANTHROPIC_HTTP_LARAVEL_CLIENT', false),
        'laravel_events' => (bool) env('ANTHROPIC_HTTP_LARAVEL_EVENTS', false),
        'telescope' => (bool) env('ANTHROPIC_HTTP_TELESCOPE', false),
        'nightwatch' => (bool) env('ANTHROPIC_HTTP_NIGHTWATCH', true),
    ],
    'context' => (bool) env('ANTHROPIC_CONTEXT', false),
    'headers' => [],
    'connections' => [], // 'support' => ['api_key' => env('ANTHROPIC_SUPPORT_API_KEY')], inheriting the rest
    'beta' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ANTHROPIC_BETA', ''))
    ))),
    'api_version' => env('ANTHROPIC_API_VERSION'),
    'base_url' => env('ANTHROPIC_BASE_URL'),
];
```

`api_version` sets the `anthropic-version` header (default `2023-06-01`; `2026-10-21` rejects `temperature`, `top_p` and `top_k` on every model). Prism reads `ANTHROPIC_API_VERSION` too, so setting it switches both. `base_url` takes a proxy or gateway URL the way the official SDKs do, without `/v1`, which the package adds unless the URL ends in it. A shell-exported `ANTHROPIC_BASE_URL` (Claude Code and the SDKs read it too) wins over `.env` for artisan and queue workers, and that host gets the API key. `auth_token` sends `Authorization: Bearer` (a Workload Identity Federation access token) when no key is set, one credential as in the official SDKs (a shell-exported `ANTHROPIC_AUTH_TOKEN`, which Claude Code reads too, reaches an app without a key); `workspace_id` sends `anthropic-workspace-id`, needed by keys not scoped to one workspace; `connect_timeout` is the Guzzle connect timeout, which streamed requests ignore; `max_retries` (default 0; the official SDKs use 2) retries connection failures, timeouts, 408/409/429 and 5xx, waiting what the API asks (one call can then take `max_retries + 1` request timeouts plus those waits, so size a job's `$timeout` and the queue's `retry_after` for it; a job that releases itself on a 429 turns them off with `withOptions(['max_retries' => 0])`); `fallback_models` (`ANTHROPIC_FALLBACK_MODELS=claude-opus-4-8`) retries a refused Messages request, streamed or not, on those models in order, redeeming the refusal's fallback credit (`Anthropic\Middleware\RefusalFallbackMiddleware`, model names only; one list for every model the app calls, so each name must be a permitted fallback of the refused model: Opus 4.8 or Opus 5 after Fable 5 or Opus 5.5, Sonnet 5 after Sonnet 5.5; no shared `FallbackState`, so each request starts from the requested model: to keep a conversation on the model that accepted, store `$response->model` and request it next turn; a request with `fallbacks` throws while it's set); `http.laravel_client` sends through Laravel's HTTP client stack so `Http::fake()`, `Http::assertSent()` and `Http::preventStrayRequests()` apply whenever they're set (off by default, since an app's catch-all `Http::fake()` would catch them); `http.laravel_events` also dispatches Laravel's `RequestSending` then `ResponseReceived` or `ConnectionFailed`, in pairs and without credential headers, which Telescope and Sentry record; every attempt (retries and fallback hops included) dispatches `Anthropic\Laravel\Events\RequestSending`, `ResponseReceived` (status, decoded JSON body, usage, meta, durationMs), `RequestFailed` (status null and `connection_error`/`client_timeout_error` without an answer) and `RateLimited` (`errorCode` `enforced_spend_limit_reached` for the spend cap), without credential headers (never put `ShouldQueue` on a listener for `RequestSending` or `ResponseReceived`: the whole body is serialized, and one with a PDF is over the queue's payload limit, which fails the call; dispatch a job with the fields you need), seen by `Event::fake()`, never under `Anthropic::fake()`; `http.telescope` records each attempt as a Telescope client request tagged `anthropic`, `model:<model>` and `req:<request id>`, credentials removed (turn on this or `laravel_events`, not both, or each call is recorded twice); `http.nightwatch` (on by default) attaches Nightwatch's Guzzle middleware when Nightwatch is installed and `laravel_client` is off; `context` adds each answer's request ID (`anthropic_request_ids`) and a Messages answer's `anthropic_input_tokens` and `anthropic_output_tokens` (a stream's once it ends) to Laravel's Context, so later log lines and dispatched jobs carry them; no event or recording carries a credential, including an MCP server's `authorization_token`; `http.middleware` takes Guzzle middleware class names, resolved from the container, and reaches only the package's own Guzzle client; `headers` (no env variable) go on every request, applied last. A config file published by an older release lacks the newer keys; re-running `anthropic:install` names what's missing.

`Anthropic::withOptions(['workspace_id' => ..., 'betas' => [...], 'headers' => [...], 'query' => [...], 'api_version' => ..., 'user_profile_id' => ..., 'max_retries' => ...])` returns a client for one tenant or feature, leaving the app-wide one unchanged; it's also how ID-only methods (`models()->retrieve()`) get betas. Under `Anthropic::fake()` it shares the fake's queue; assert with `Anthropic::assertSentWithOptions(Messages::class, ['workspace_id' => ...])`.

`ANTHROPIC_BETA` takes a comma-separated list of beta names (`ANTHROPIC_BETA=compact-2026-01-12`). They go out in the `anthropic-beta` header on every request, merged with any `betas` array you pass on a single call.

If the config has neither `api_key` nor `auth_token` (and laravel/ai has no Anthropic key either) when the client resolves, the deferred service provider throws `Anthropic\Laravel\Exceptions\ApiKeyIsMissing`. The binding is a singleton, so `Anthropic::messages()`, `app('anthropic')`, and `app(\Anthropic\Contracts\ClientContract::class)` all resolve the same instance.

Raise `ANTHROPIC_REQUEST_TIMEOUT` to 60+ seconds for extended thinking on high/max effort, code execution with slow scripts, or very large contexts. On a stream the timeout applies to each read: one that sends nothing for twice as long throws a `TimeoutException`, so keep it above the longest silence of a model that thinks without showing it. In a job, `ThrottlesAnthropic` releases that without counting it against `$maxExceptions`, and each run may be billed.

## The Facade

`Anthropic\Laravel\Facades\Anthropic` is the only entry point for application code:

```php
use Anthropic\Laravel\Facades\Anthropic;

Anthropic::messages();     // Messages resource
Anthropic::batches();      // Message Batches
Anthropic::models();       // Models
Anthropic::files();        // Files (upload, list, download, delete)
Anthropic::completions();  // Deprecated Text Completions: the API answers 404
```

Don't instantiate `Anthropic\Client` directly in Laravel code; the container binding already does that. If you need a custom HTTP client or headers, see the factory section at the end.

## Five things that surprise people

These are the pitfalls that actually cause bugs. Internalize them before writing code against the SDK.

### 1. Property casing is inconsistent by design

DTO casing matches the wire format from the API, so different response shapes use different conventions. Don't normalize.

| DTO | Casing | Example |
|-----|--------|---------|
| `CreateResponse` top level | snake_case | `$r->stop_reason`, `$r->stop_sequence` |
| `CreateResponseUsage` (nested) | camelCase | `$r->usage->inputTokens`, `$r->usage->cacheCreationInputTokens`, `$r->usage->inferenceGeo`, `$r->usage->serviceTier` |
| Content blocks | snake_case | `$block->type`, `$block->tool_use_id`, `$block->partial_json` |
| Stream event DTOs | snake_case | `$event->content_block_start`, `$event->delta` |
| `CountTokensResponse` | camelCase | `$r->inputTokens` |
| Batch / Models / Files responses | camelCase | `$r->processingStatus`, `$r->requestCounts`, `$r->displayName`, `$r->maxInputTokens`, `$r->mimeType`, `$r->sizeBytes` |

When in doubt, `dump($response)` or consult `/mozex/anthropic-php` via Context7 or the docs site. Guessing usually produces `PropertyNotFound` errors at runtime.

### 2. Tool dispatchers key on `toolset_name` and `name`

With the computer or browser toolset (`['type' => 'computer_toolset_20260801']`, `['type' => 'browser_toolset_20260801']`), their member tools (`screenshot`, `left_click`, `navigate` ...) arrive as ordinary `tool_use` blocks with `toolset_name` set to `'computer'` or `'browser'`; a custom tool's call has `toolset_name` `null`. A custom tool may share a member's name, so dispatch on the pair, never on `name` alone, and echo `toolset_name` on every member's result (only on those; the API rejects a member result without it):

```php
foreach ($response->content as $block) {
    if ($block->type !== 'tool_use') {
        continue;
    }

    if ($block->toolset_name !== null) {
        $results[] = [
            'type' => 'tool_result',
            'tool_use_id' => $block->id,
            'toolset_name' => $block->toolset_name,
            'content' => app($toolsets[$block->toolset_name])->run($block->name, $block->input),
        ];

        continue;
    }

    $results[] = [
        'type' => 'tool_result',
        'tool_use_id' => $block->id,
        'content' => json_encode(app($toolRegistry[$block->name])->handle($block->input)),
    ];
}
```

Don't skip a `tool_use` whose `$block->caller->type` is `'code_execution_20260120'`. That's programmatic tool calling: code Claude runs in the sandbox called your tool and is paused waiting for the result (it times out after about four minutes). Run it like a direct call. The answering `user` message must hold only `tool_result` blocks (string or `text` content, no text after them), and the request must pass the paused response's `container` id and the same `tools`.

### 3. `pause_turn` is not an error

Long-running turns can return `stop_reason: 'pause_turn'` instead of `'end_turn'`. The response is valid and complete for the work done so far. To resume, echo the content back as the next assistant message. No special parameter needed.

```php
do {
    $response = Anthropic::messages()->create([
        'model' => 'claude-sonnet-5-6',
        'max_tokens' => 8192,
        'messages' => $messages,
    ]);

    $messages[] = [
        'role' => 'assistant',
        'content' => array_map(fn ($block) => $block->toArray(), $response->content),
    ];
} while ($response->stop_reason === 'pause_turn');
```

This pattern fits naturally inside a queued job where each iteration can take a while.

### 4. Refusals return HTTP 200

When safety classifiers intervene, `stop_reason` is `'refusal'` and `stop_details` is populated. The HTTP response is still 200, and no exception is thrown. Branch on `stop_reason` explicitly:

```php
if ($response->stop_reason === 'refusal') {
    Log::warning('Claude refused', [
        'user_id' => auth()->id(),
        'category' => $response->stop_details->category,    // 'cyber', 'bio', 'frontier_llm', 'reasoning_extraction', 'general_harms', or null
        'explanation' => $response->stop_details->explanation,
    ]);
    return back()->with('error', 'Your request could not be processed.');
}
```

`stop_details` is `null` on normal completions, so guard before reading it. Treat `category` as the machine-readable signal; `explanation` text isn't stable between calls, so don't parse it. Re-sending the same conversation usually gets another refusal: drop or rephrase the turn that caused it first.

When streaming, the refusal arrives on the `message_delta` event, possibly after text has already streamed: check `$event->delta->stop_reason === 'refusal'`, read `$event->delta->stop_details?->category`, and discard the partial text (clear it in the UI too).

On every Claude 5 model except Sonnet 5, Haiku 5.5 and Mythos 5 you can pass `'fallbacks' => 'default'` with the `server-side-fallback-2026-07-01` beta so the API retries a refused request on another model. Check `usage->iterations` for a `fallback_message` entry to see which model actually served the turn; see the docs Messages page for the full flow. `ANTHROPIC_FALLBACK_MODELS` does it client-side instead, streams included: a refused stream goes on with the fallback's events behind a `fallback` block (usually carrying on from the refused partial), under one `message_start`.

### 5. Mid-stream errors arrive after HTTP 200

Streamed responses started successfully before the error happened, so the status code is 200, but the client still throws `ErrorException` when the failing event arrives. Always wrap the iteration:

```php
try {
    foreach ($stream as $event) { /* ... */ }
} catch (\Anthropic\Exceptions\ErrorException $e) {
    // log, retry, or surface to the user
}
```

## Messages API

`Anthropic::messages()->create(...)` is the main call. At minimum: `model`, `max_tokens`, and a non-empty `messages` array. Everything is pass-through: the array ships to the API as JSON with no validation, no coercion, no casing rewrites. New API parameters work the day Anthropic ships them.

```php
$response = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => 'Hello, world'],
    ],
]);

$response->id;
$response->stop_reason;
collect($response->content)->firstWhere('type', 'text')?->text;
$response->usage->inputTokens;
```

Messages alternate `user` and `assistant`, starting with `user`. `system` is normally a *separate top-level string*. Newer models (Claude 5 except Sonnet 5, and Opus 4.8) also accept a `['role' => 'system', 'content' => '...']` message partway through `messages`, never first and never between a `tool_use` and its `tool_result`.

Every Claude 5 model thinks by default, so a reply can start with a `thinking` block: read the answer with `collect($response->content)->firstWhere('type', 'text')?->text` rather than `content[0]`.

Sampling parameters: Claude 5 models, Opus 4.8 and Opus 4.7 return a 400 for any non-default `temperature`, `top_p` or `top_k`.

### Multi-turn

The API is stateless, so send the full history every request. Typical Laravel pattern pulling from Eloquent:

```php
$messages = $conversation->messages()
    ->latest('id')->take(20)->get()->reverse()
    ->map(fn ($m) => ['role' => $m->is_assistant ? 'assistant' : 'user', 'content' => $m->content])
    ->toArray();
```

### Vision

Pass `content` as an array of content blocks. Supported media types: `image/jpeg`, `image/png`, `image/gif`, `image/webp`. Common pattern with `Storage`:

```php
use Illuminate\Support\Facades\Storage;

['type' => 'image', 'source' => [
    'type' => 'base64',
    'media_type' => Storage::disk('s3')->mimeType('uploads/photo.jpg'),
    'data' => base64_encode(Storage::disk('s3')->get('uploads/photo.jpg')),
]]
```

Or by URL: `['type' => 'image', 'source' => ['type' => 'url', 'url' => '...']]`. Multiple images in one message work; add more blocks.

### User tracking

Pass an opaque identifier (UUID, hash) via `metadata.user_id`. It surfaces in the Anthropic Console for analytics and abuse detection. Never names or emails.

```php
'metadata' => ['user_id' => auth()->user()->uuid],
```

### Long requests belong in queues

Put `new \Anthropic\Laravel\Queue\ThrottlesAnthropic('claude-sonnet-5-6')` in a Claude job's `middleware()`: it fails the job on the monthly spend cap (a 429 with `enforced_spend_limit_reached`, dispatching `SpendCapReached`) and on 400/401/402/403/404/413/422, and releases it on other 429s, 529, 408, 409, 5xx and connection errors for `retry-after` (else the rate-limit reset, else a doubling backoff), holding back every job of the same key meanwhile. One key per rate-limit class; `->budget(20000)` waits for the reset while the last answer left fewer tokens; `->concurrency(5)` caps parallel calls (`Cache::funnel`). Turn the client's retries off in the job (`Anthropic::withOptions(['max_retries' => 0])`), bound it by `retryUntil()` (each release is an attempt) and set `$maxExceptions` (with `retryUntil()`, `--tries` no longer stops a job that throws). On the sync queue or run directly, the error goes to the caller.

Anything with extended thinking, code execution, or large context pushes past typical HTTP timeouts. Dispatch to a queue and raise both `ANTHROPIC_REQUEST_TIMEOUT` and the job's `$timeout`, then make sure the queue connection's `retry_after` in `config/queue.php` is larger than the job's `$timeout`. With a smaller `retry_after`, the worker releases the job to another process while the first is still waiting on Claude: the job runs twice and the call is paid twice. With `ANTHROPIC_MAX_RETRIES` on, count every attempt: up to `max_retries + 1` request timeouts plus the waits between them. Each fallback model gets a whole timeout too. `php artisan anthropic:doctor` checks the default queue connection's `retry_after` against `request_timeout × (max_retries + 1) × (1 + fallback models)` plus the backoff, exits non-zero when it's too short, and warns about a Horizon supervisor `timeout` below it (a job's `$timeout` wins over it). A streamed call's `request_timeout` is only the longest gap between chunks, so size a streaming job's `$timeout` and `retry_after` for the whole answer.

### Compaction

On-demand compaction (beta `compact-2026-09-04`, `'compaction' => ['type' => 'summarize']`) returns one signed `compaction` block with `stop_reason: 'compaction'`; any other stop reason means no summary, so keep the history. On every later request, with the same beta header, send the block exactly as `toArray()` returns it (`signature` included, no extra keys), first in `messages`, and drop the turns it summarized. Threshold compaction (`compact-2026-01-12`, `'context_management' => ['edits' => [['type' => 'compact_20260112']]]`) also expects its `compaction` block back unchanged.

### More request options

- **Mid-conversation tool changes** (beta `mid-conversation-tool-changes-2026-07-01`, or `inline-tools-2026-09-15` on the Claude API for inline definitions): a `role: system` message whose content is `tool_addition` or `tool_removal` blocks (`['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'get_weather']]`) adds or removes tools without editing `tools`, which would break the prompt cache.
- **Cache diagnostics** (GA, no header): send `'diagnostics' => ['previous_message_id' => null]` on the first turn and the previous response's `id` after that; `$response->diagnostics?->cache_miss_reason?->type` says why the cache missed (`system_changed`, `tools_changed` ...).
- **Fast mode**: `'speed' => 'fast'` on Fable 5.2 and Opus 5.5 (GA, no header; Opus 5.6 on Google Cloud only); `$response->usage->speed` reports what served it, `$meta->fastInputTokenLimit` its own rate limit. Not available with batches.
- **Dropped thinking on replay** (beta `thinking-binding-controls-2026-08-01`): `'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']]` drops replayed thinking blocks that no longer match (another model, an edited history) instead of failing; `$response->input_transformations` lists them (`thinking_dropped` with a `path` and `reason`).

## Message threads

`Anthropic::messages()->thread([...create() fields...])` keeps the conversation on the API's side (beta `message-threads-2026-08-12`, added by the thread): the first `send()` creates the thread, each later one sends only its new messages with `thread: {type: continue, previous_message_id}`. `sendStream()` returns the package's stream (the turn stays in progress until it ends or is dropped). A lost or already-continued thread replays as a new thread with the whole history; a refusal, a `schema_enforcement_failed` reply (send the same message again), a fallback model's reply, or one cut off by `max_tokens` on a tool call starts a new thread (that call left out unless a result answers it); a turn that would continue a thread with another `system` or `tools` throws a `LogicException` (use `tool_addition`/`tool_removal` blocks in a `system` message). A thread lives in one PHP process: cache `json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION)` and call `->restore($json)` on a new `thread([...])` to carry a conversation across requests (it goes on from the last reply; keep the JSON text, since arrays lose a nested `{}`); for a streamed turn, save it in the stream's `onEnd()`, when its reply is recorded. Fallback models don't step in on a `continue` turn (it holds only the new messages): after a continuing turn's refusal, send the message again, which goes as a new thread. Under `Anthropic::fake()` each turn is a recorded `create()`, or `createStreamed()` for `sendStream()`.

## Resumable Messages

`max_resumes` (`ANTHROPIC_MAX_RESUMES`, per connection, 0 is off) finishes a Messages turn that stopped at `max_tokens`, at the server timeout or with `pause_turn`, with up to that many more billed requests, and gives one reply, streamed or not (beta `resumption-2026-10-08`, added for you). Set `max_retries` too: a resuming request that fails for good throws and loses the turn. A turn that hits the limit or gets no token (short replies, strict tools, output formats) comes back with the cut block in `$response->incomplete_content[0]`, not in `content`, and `$response->resumptionToken()`. `'resumption' => ['type' => 'disabled']` turns it off for one call. An enforced token budget that runs out stops the resuming and gives the reply as it is. It throws beside `fallback_models` on one connection. Threads, tool runs and stored conversations resume their turns too, and keep the token of one that stopped at the limit: `$thread->isPaused()` says so, and `send()` (or `runTools($tools)`, or a new runner over the thread) without a message goes on with it for 24 hours. A message ends the paused turn instead, with the text it was cut in for Claude to see. A reply cut with no token isn't paused: `send()` without a message starts that turn again.

## Stored conversations

For a chat kept in the database (publish `--tag=anthropic-conversation-migrations`, then migrate): `use HasClaudeConversations` on the owner, `$conversation = $user->startClaudeConversation([...create() fields...])` (or `Conversation::start($parameters, $owner, Conversation::THREAD, connection: 'support')`), then `$conversation->send('...')`, `->stream('...')->toEventStream()` (stored when the stream ends, locked until then), `->runTools([LookupOrder::class], '...')` (every runner turn stored, none of a run that ends in a `refusal`; after a `schema_enforcement_failed` reply, run again without a message when the run had a reply before it, else with the message; pass the tools on each run) and `->fork(at: 4)`. Every message is stored as exact JSON text in `longText` (never `json`: reordered keys miss the prompt cache), so thinking signatures, tool and server tool blocks, compaction and a parameterless call's `{}` replay as they came. Replay mode (default) sends the whole history each turn (add a top-level `cache_control` for automatic caching); thread mode lets the API keep it and still stores it. Each turn takes a cache lock (`ANTHROPIC_CONVERSATIONS_LOCK_STORE`, shared by every server; `LOCK_SECONDS` above the longest turn), so a concurrent turn waits (`LockTimeoutException` after `wait_seconds`); when a lock expired under a turn, the second of the two to finish throws `ConversationChanged` and stores nothing, its request already billed. Tool definitions stay with the conversation, handlers don't (pass the tools to every `runTools()`; a threaded one starts with them); a failed run keeps its finished turns (run again without a message); a refusal takes back its message, and what the turn sent without being given it (a failed run's results, a paused turn resumed, a cut-off message sent again); after a `pause_turn` reply, or one whose `resumptionToken()` isn't null, call `send()` (or `runTools($tools)`) again without a message; `system` and tool definitions stay as the conversation started, or models from Claude 5.1 on refuse the earlier thinking (say what's new in a `system` message after the user's, or send `drop_block` with every later turn); no turn inside your own `DB::transaction()`; the package's columns aren't mass assignable; `runTools()`'s third argument is fields for that run only; an MCP server's `authorization_token` is never stored, so pass `mcp_servers` with each turn. Prune with `model:prune --model="Anthropic\Laravel\Conversations\Conversation"` and `ANTHROPIC_CONVERSATIONS_PRUNE_DAYS`. `Anthropic::fake()` scripts the replies; the tables must exist in tests.

## Streaming

`createStreamed()` takes the same shape as `create()` and returns an iterable `StreamResponse`. The client skips `ping` and ends the loop at `message_stop`. Your loop sees these five event types, plus any type the API adds later, so always branch on `$event->type`:

- `message_start`: full envelope plus initial usage
- `content_block_start`: `$event->index`, `$event->content_block_start->type`
- `content_block_delta`: `$event->delta->type` is `text_delta`, `input_json_delta`, `thinking_delta`, `signature_delta`, or `citations_delta`
- `content_block_stop`: `$event->index`
- `message_delta`: final `stop_reason` and usage; `$event->delta->stop_details` on a refusal, `$event->delta->container` after code execution

```php
foreach ($stream->text() as $delta) {   // text deltas only
    echo $delta;
}

$message = $stream->finalMessage();     // reads the rest; a CreateResponse as create() returns it
```

`finalText()` joins the text blocks; `currentMessage()` is the message so far (`stop_reason` null mid-stream). Callbacks run as events are read, before the loop gets them: `onText(fn (string $delta) => ...)`, `onThinking()`, `onContentBlock(fn (CreateResponseContent $block) => ...)` (a tool call with `input` decoded), `onMessage(fn (CreateResponse $message) => ...)`, `onEvent()`. `Anthropic\Responses\Messages\MessageAccumulator` folds decoded events read another way (`->add($event)`, `->message()`).

Some blocks arrive whole in `content_block_start` with no deltas: an on-demand `compaction` block (its `content` is a string there, with `signature`), `fallback` and `advisor_tool_result`.

### To the browser

Return the stream from a route: `->toEventStream()` for `useEventStream` (`@laravel/stream-react|vue|svelte`; pass `glue: ''`, or deltas are joined with spaces), `->toTextStream()` for `useStream`, `->toVercelStream()` for the AI SDK's `useChat` (header `x-vercel-ai-ui-message-stream: v1`, ends in `data: [DONE]`; server tools aren't sent). Every stream `Anthropic::messages()->createStreamed()` (or a connection's) returns has them, under `Anthropic::fake()` too; an injected `ClientContract`'s stream doesn't, so inject `AnthropicManager` or call `->as(\Anthropic\Laravel\Responses\StreamResponse::class)` before reading. `useStream` and `useChat` POST, so those two go on a `Route::post`.

```php
Route::get('/conversations/{conversation}/reply', fn (Conversation $conversation) => Anthropic::messages()
    ->createStreamed([...])
    ->onMessage(fn (CreateResponse $message) => $conversation->messages()->create(['role' => 'assistant', 'content' => $message->toArray()['content']]))
    ->toEventStream());
```

`EventSource` is GET only: POST the user's message, then stream the reply from a GET route. `toEventStream()` sends each line of a delta on its own `data:` line, and on a failure reports it and sends an `error` event (the API's type and message only), then always the `</stream>` marker, so the browser doesn't reconnect and bill the call again. A stream cut off upstream is reported and sent as an error too. The event streams send `: keep-alive` after 15 quiet seconds while events arrive that the browser isn't sent; with `thinking.display: 'omitted'` nothing arrives while Claude thinks, so the proxy's read timeout must outlast the think. They also send `X-Accel-Buffering: no`. All three stop on `connection_aborted()`, which works under PHP-FPM: under Octane, Swoole runs the reply to the end (billed in full) and RoadRunner buffers a `StreamedResponse` whole. No refusal signal reaches the browser: check `stop_reason` in `onMessage()`. A GET reply route bills on every open, a reload included: stream only when the last stored message is the user's. Never hand-roll a `StreamedResponse` with `ob_flush()`.

### Broadcasting, Livewire and cancel

From a queued job, `$message = $stream->broadcastTo(new PrivateChannel("chat.{$id}"))` sends anonymous broadcasts with `sendNow()`: `claude.delta` (`text`, `sequence`) every 50 ms (`everyMs:`, checked as events arrive) and before anything but text (a tool call, a block start), each payload under 6,000 bytes as Reverb receives it (`maxBytes:`, at least 256) and cut between characters; `claude.fallback` (`from`, `to`) when a fallback takes over a refused stream; `claude.done` (`id`, `stop_reason`); or `claude.error` (`type`, `message`) on a failure or a cut-off stream, then the exception is thrown on (a retried job starts again at `sequence` 0). A failing broadcaster is reported and its later deltas skipped, the stream still read, the closing event still tried. It returns the final message to save and never broadcasts tool calls or the whole message. Echo listens with a leading dot: `useEcho(channel, ['.claude.delta', '.claude.done', ...], ...)`. In a Livewire component, `use Anthropic\Laravel\Livewire\InteractsWithClaudeStreams;` then `$this->answer = $this->streamClaude($stream, to: 'answer')` (the first update replaces the element; `replace: true` sends the text so far each time); it calls `stream()` with named arguments, so Livewire 3 and 4 both work; not under Octane. `broadcastTo()` reads to the end: to cancel mid-generation, loop over `$stream->text()` yourself, check a `Cache::pull("stop-stream-{$id}")` flag and `break`.

`$stream->meta()` returns the same `MetaInformation` object as on a regular response; headers arrive at the start of the stream.

## Tool use

Define tools with JSON Schema `input_schema`. Write clear descriptions: Claude uses them to pick the right tool and the right arguments. Add `'strict' => true` to hold a call to the schema, and run tools only when `stop_reason` is `tool_use`.

```php
'tools' => [[
    'name' => 'get_weather',
    'description' => 'Get the current weather in a given location',
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'location' => ['type' => 'string', 'description' => 'City and state, e.g. San Francisco, CA'],
        ],
        'required' => ['location'],
    ],
]]
```

Reading the call:

```php
$block = $response->content[1];
$block->type;   // 'tool_use'
$block->id;     // 'toolu_...'
$block->name;
$block->input;  // array
$response->stop_reason; // 'tool_use'
```

Send results back as a new `user` turn containing `tool_result` blocks. `tool_use_id` must match the `id` from the call. Set `'is_error' => true` on failures.

`tool_choice` variants: `['type' => 'auto']` (default), `['type' => 'any']`, `['type' => 'tool', 'name' => '...']`, `['type' => 'none']`. Every Fable, Mythos, Opus and Sonnet model from Claude 5.1 on returns a 400 for `any` and `tool`, and so does budget-based thinking; use `auto` with `'strict' => true` there.

A tool call with no parameters has `input` as an `ArrayObject` in `toArray()`, which encodes as `{}`; the API rejects a replayed `"input": []`. So send `$response->toArray()['content']` back as is.

See pitfall #2 above for dispatching on `toolset_name` and answering programmatic calls.

Tool classes (`php artisan make:anthropic-tool GetWeather` writes one in `app/Tools`) are invokable: `__invoke()`'s parameters become the input schema (the same types and `#[Description]`/`#[Constraints]`/`#[ListOf]` attributes as structured output classes), and the class's `#[Description]` the description. `Anthropic::tool(GetWeather::class)` resolves it from the container and returns an `Anthropic\Tools\Tool`:

```php
$weather = Anthropic::tool(GetWeather::class);   // or Anthropic::tool(fn (string $location) => ..., name: 'get_weather')
'tools' => [$weather->toArray()],                  // name: get_weather; options: ['strict' => true] sanitizes the schema

foreach ($response->content as $block) {
    if ($weather->handles($block)) {               // name match, never a toolset member
        $results[] = $weather->result($block);     // tool_result with the matching tool_use_id
    }
}
```

`Anthropic::messages()->toolRunner($params, [GetWeather::class, $tool], maxIterations: 10)->runUntilDone()` runs the whole loop (over a message thread unless `thread: false`): tools run, results go back, it stops at a reply without calls, and `pause_turn` resumes. A tool's exception answers Claude with `is_error` and its message, gets reported, and every call fires `Anthropic\Laravel\Events\ToolCalled`. With `stream: true` it yields each turn's stream (the package's `StreamResponse`), read inside the loop: the runner reads the rest once the body is done, so wrap the whole run in one `response()->eventStream()` instead of returning a turn's `toEventStream()`. `runToolsEagerly: true` starts each call once Claude moves on from it, while the reply streams (`deferToolCall()` holds one); `->withTracing()` adds OpenTelemetry spans (needs `open-telemetry/api`). `pushMessages()`/`setMessagesParams()` while handling a reply take that turn over; `addTools()`/`removeTools()` change tools without touching `tools`, under the `inline-tools-2026-09-15` beta, and take `Tool` objects (`Anthropic::tool(GetWeather::class)`), never class names (`removeTools()` also takes a tool's name).

For a tool that takes minutes, use async tools (Claude Opus 4.8 and the Claude 5 models) on a stored conversation: put `Anthropic\Tools\WaitTool::class` among the tools of every `runTools()` (a conversation that begins with `send()` gets its tools in the start fields, as objects: `[Anthropic::tool(ExportOrders::class), new WaitTool]`, never class names), give the tool's `__invoke()` an `Anthropic\Tools\ToolCall $call` parameter (left out of the schema), dispatch a job with the conversation and `$call->id`, and return `new Anthropic\Tools\ToolRunning('Started export 12. It is still running.')`. The run ends while the job works. The job calls `$conversation->finish($toolUseId, $result)` (a `ToolError` in its `failed()`, or Claude waits for good; `progress()` for updates), then dispatches a small job of its own with `$tries` and `$backoff` that calls `$conversation->continueRun($tools)`: it returns the reply, or `null` with no request when another turn took the result, the conversation is paused, or a run of the same process has it (the `sync` queue). `runningCalls()` lists what still runs; `send()` works meanwhile. Needs the `anthropic_conversation_results` table (`--tag=anthropic-conversation-results-migration` for an app that has the older conversation tables). Have tools that pay, delete or deploy check their approval in the app's own records. Batches refuse async tools.

`new Anthropic\Laravel\Tools\DiskMemoryTool(Storage::disk('s3'), "memories/{$user->id}")` is the memory tool on a disk, a runner tool like any other: Claude's paths are kept inside the directory, the answers are the docs', and a directory with an empty part (an ID that's missing) throws. A computer or browser toolset is a class extending `Anthropic\Tools\Toolsets\ComputerToolset` or `BrowserToolset`, its members overridden methods (`screenshot()`, `leftClick()`; the browser's `navigate()`), a browser one implementing `browserState()`, passed to the runner by class name; a computer one serving `type`, `key` or `hold_key`, or a browser one turning on `javascript_exec`/`file_upload` in `configs` (off by default), passes a `confirm` callback to the parent constructor. A member's exception reaches Claude as `Error: <message>` but isn't reported; a `ToolsetException` (a setup or contract mistake) stops the run.

`result()` checks the input against the schema first (a failure is an `is_error` result listing the errors) and turns a thrown `Anthropic\Exceptions\ToolError` into `is_error: true` with its content. Any other exception propagates from `result()`, so a secret in its message never reaches Claude; the tool runner instead answers with the message (and reports the exception), so a tool run there catches what can carry a secret, a `QueryException`'s SQL say, and throws a `ToolError`.

## Structured output

`structured()` asks for JSON matching a schema, checks the reply and returns it: the class built, or the checked array.

```php
$contact = Anthropic::messages()->structured([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => $prompt]],
], Contact::class);
```

The schema can be a class (built from its constructor: a defaulted parameter is optional, a nullable one is asked for with `null` allowed, a backed enum is an `enum`, an `array` needs `#[ListOf(...)]` or a `@param list<...>`), an `Illuminate\JsonSchema` type, a laravel/ai-style array of property types, a validation-rules array (also checked by Laravel's validator, so `exists` and other rules no schema can say still apply; returns `validated()`; mark a field `required` or `nullable`, since Claude can skip one that's neither even when the input has its value), or a raw JSON schema array (sent as it is). A reply that fails the check is retried once with what's wrong (a second billed call; `retries: 0` turns it off). A failed reply that also calls a tool isn't retried. Output that never matched the schema (`stop_reason` `schema_enforcement_failed`, on models later than Claude 5.5) gets the same request sent again, out of the same retries; with `create()`, discard that reply, run none of its calls and send the request again. A `pause_turn` goes on, five times at most. A refusal, a `max_tokens` cut-off, no JSON or a second failure throws `Anthropic\Exceptions\StructuredOutputException` (`reason`, `errors`).

For a request built by hand: `'output_config' => ['format' => Anthropic\Laravel\Schema\Schema::format(Contact::class)]`, then `$response->parse(Contact::class)`. Never pass a class name as `output_config.format` itself: parameters go to the API as they are.

## Extended thinking

Two modes:

- **Adaptive**: `'thinking' => ['type' => 'adaptive']`, the default on every Claude 5 model and opt-in on Opus 4.8, 4.7, 4.6 and Sonnet 4.6. Use `'output_config' => ['effort' => 'low'|'medium'|'high'|'xhigh'|'max']` to guide depth; `$model->capabilities?->effort` says which levels a model takes.
- **Budget-based**: `'thinking' => ['type' => 'enabled', 'budget_tokens' => 10000]`, for Opus 4.5 and Haiku 4.5. Deprecated on Opus 4.6 and Sonnet 4.6; Claude 4.7 and later return a 400.

Turning thinking off: the Fable and Mythos models, Opus 5.6, Opus 5.5 and Sonnet 5.6 reject `'type' => 'disabled'`; Sonnet 5.5 takes `'type' => 'between_tools'` instead (effort `high` or below).

Response content may include `thinking` (with `signature`), `redacted_thinking` (opaque `data`), and `text` blocks. `display` defaults to `'omitted'` on Claude 5 models, Opus 4.8 and Opus 4.7: the `thinking` field is empty but `signature` is still present. Pass `'display' => 'summarized'` to get the reasoning text, or `'titles'` with the `thinking-display-titles-2026-12-01` beta on a stream for short status lines: `->onThinking(fn (string $title) => ...)` gets each one.

Preserve `signature` verbatim. The server uses it to verify thinking integrity on follow-up turns. When doing multi-turn with thinking, pass the full content array (including thinking blocks) back as the assistant message: `array_map(fn ($b) => $b->toArray(), $response->content)`.

Interleaved thinking with tools activates automatically when you combine `thinking` (adaptive) and `tools` in the same request.

## Server tools

These run on Anthropic infrastructure; add to `tools` and results come back in the response.

**Web search**: `['type' => 'web_search_20250305', 'name' => 'web_search']`. Options: `max_uses`, `allowed_domains`, `blocked_domains`, `user_location`. Version `web_search_20260209` adds dynamic filtering and requires code execution enabled alongside.

**Code execution**: `['type' => 'code_execution_20250825', 'name' => 'code_execution']`. Version `code_execution_20260120` adds REPL state persistence and programmatic tool calling.

**Container persistence**: the sandbox lives 30 days. Reuse it by passing top-level `'container' => $response->container['id']` on follow-ups. Store the ID on your Eloquent model.

**`container_upload` blocks**: when Claude writes a file inside the container, a block with `file_id` appears. Pair with the Files API to download and forward.

**Server tool errors still return HTTP 200**. The error is inside the result block's `content`: `$block->content['type']` ends in `_error`, `$block->content['error_code']` gives the reason.

Usage counts: `$response->usage->serverToolUse?->webSearchRequests` / `webFetchRequests` / `codeExecutionRequests` / `toolSearchRequests`.

**MCP connector** (beta, `mcp-client-2025-11-20`, or `McpServer::BETA_WITH_IMAGES` in its place for the images tools return): `'mcp_servers' => [['type' => 'url', 'url' => 'https://...', 'name' => 'crm', 'authorization_token' => $token]]` plus `['type' => 'mcp_toolset', 'mcp_server_name' => 'crm']` in `tools`. Results come back as `mcp_tool_use` (`server_name`) and `mcp_tool_result` (`is_error`) blocks; your code doesn't run them. Under `mcp-client-2026-09-15` a response can start with an `mcp_tool_listing` block, so don't assume `content[0]` is text. For the app's own laravel/mcp server, `$server = Anthropic::mcpServer('/mcp/orders', token: $sanctumToken)` (the path given to `Mcp::web()`, put on `APP_URL`, never the request's host; it throws unless that's https; pass `name:` with a full URL) gives `$server->toArray()` for `mcp_servers`, `$server->toolset()` for `tools` and `McpServer::BETA` (`Anthropic\Tools\Mcp\McpServer`) for `betas`; keep the token short-lived and ability-scoped. To run an MCP server's tools from the app instead, `Anthropic::mcpTools('github')` (a laravel/mcp client or its registered or configured name) gives runner tools, each call made through the client and firing `ToolCalled`, a client failure answering Claude without the server's URL; it lists the tools, so it connects; a tool name with a dot is left out with a log warning (the client's `exceptTools()` leaves it out quietly), and `prefix: 'gitlab_'` tells two servers' tools of one name apart, which the API refuses otherwise; `Anthropic::fake()` doesn't reach the MCP client, so tests register their own with `Mcp::registerClient()` or use `Http::fake()`.

**Advisor tool** (beta, `advisor-tool-2026-03-01`): `['type' => 'advisor_20260301', 'name' => 'advisor', 'model' => 'claude-opus-5-6']`. Its `advisor_tool_result` blocks (usually encrypted) go back unchanged on later turns, with the beta header.

**Programmatic tool calling**: mark custom tools with `'allowed_callers' => ['code_execution_20260120']`; see pitfall #2 for answering those calls.

For the full list of result block types (`web_search_tool_result`, `bash_code_execution_tool_result`, `text_editor_code_execution_tool_result`, etc.) and the tool version history, fetch `/mozex/anthropic-php` via Context7 or the docs site.

## Citations

Enable per document content block with `'citations' => ['enabled' => true]`. The response splits into multiple text blocks; cited claims have a `citations` array, linking phrases don't.

Five citation types: `char_location`, `page_location`, `content_block_location`, `web_search_result_location`, `search_result_location`. All include `cited_text`. Document-based types include `document_index` (zero-indexed, matching the order you passed documents) and `document_title`.

Web search citations are automatic; you don't enable them explicitly. Streaming delivers citations as `citations_delta` events on the delta object.

For per-type field lists, fetch `/mozex/anthropic-php` via Context7 or the docs site.

## Token counting

Same shape as `create()`. Returns a single `inputTokens` field (camelCase). Include `tools` and `system` if they'll be in the real request, since both contribute to the count. Common use: trim conversation history before hitting context limits.

```php
$parameters = Anthropic::messages()->trimToFit($parameters, 150000); // drops the oldest turns until it fits
Anthropic::messages()->fits($parameters, 150000);                    // true or false
```

Both take `create()`'s parameters as they are (only what `count_tokens` takes is sent) and count input tokens only. `trimToFit()` cuts only before a user turn without a `tool_result`, keeps the system prompt and tools, and throws `Anthropic\Exceptions\InvalidArgumentException` (not SPL's) when even the last turn is over. A thinking conversation needs `thinking.block_binding.prefix_mismatch_behavior: 'drop_block'` (beta `thinking-binding-controls-2026-08-01`) or models from Claude 5.1 on can reject the kept thinking (Opus 5.6 and Sonnet 5.6 always do). Validation: `['bail', ..., new \Anthropic\Laravel\Rules\FitsInTokens(4000, 'claude-sonnet-5-6')]` (`->withSystem()`, `->onConnection()`; too large to count fails, another API error throws). CLI: `php artisan anthropic:count-tokens "text" --model=... [--file=] [--system=]`.

## Models

```php
$response = Anthropic::models()->list();

foreach ($response->data as $model) {
    $model->id;              // 'claude-sonnet-5-6'
    $model->displayName;
    $model->maxInputTokens;  // context window
    $model->maxTokens;       // max output
    $model->capabilities?->imageInput->supported;    // capabilities can be null
    $model->capabilities?->thinking->types->adaptive->supported;
    $model->capabilities?->effort->max->supported;
}
```

Pagination: `limit` (default 20, max 1000), `after_id`, `before_id`. `iterate()` (on `models()`, `batches()` and `files()`) walks every page, a generator yielding one item at a time and requesting each page only when the loop reaches it; `LazyCollection::make(fn () => Anthropic::models()->iterate())` gives it collection methods. `['lifecycle' => ['retired']]` filters by stage (up to three of `active`, `deprecated`, `retired`; retired models appear only when asked for). Each list item is a full `RetrieveResponse`. `maxInputTokens`, `maxTokens`, `capabilities`, `firstId` and `lastId` can be `null`.

Lifecycle: `$model->lifecycle` (`'active'`, `'deprecated'`, `'retired'`), `$model->line` (`'sonnet'` ...), `$model->deprecatedAt`, `$model->retiresAt`. A scheduled check that logs a warning when a model the app uses is `deprecated` or `retired` catches retirements early (`lifecycle` is `null` on fakes and when the API doesn't send it).

Cache the list so you're not hitting the API per request:

```php
$models = Anthropic::models()->cached(); // every model, Cache::flexible for 1h fresh, up to a day stale; per connection and key; never under the fake
```

`php artisan anthropic:models` lists them; `php artisan anthropic:ping` checks the key with that call (no tokens); `php artisan anthropic:chat --model=...` chats in the terminal, streamed.

The full capability tree (batch, citations, codeExecution, imageInput, pdfInput, structuredOutputs, thinking types, effort levels, and the versioned contextManagement strategies map) is extensive. Fetch `/mozex/anthropic-php` via Context7 or the docs site for the exact shape.

## Usage ledger

Opt-in: `php artisan vendor:publish --tag=anthropic-migrations`, migrate, `ANTHROPIC_LEDGER=true`. Every billed Messages call, stream (once it ends or is dropped) and `Anthropic::batch()` result writes a row to `anthropic_requests` (`Anthropic\Laravel\Ledger\AnthropicRequest`: tokens by kind, model, connection, request ID, `billable` morph, `feature`; no prices). Bill calls with `Anthropic::for($user, feature: 'summaries')->messages()->create([...])` (hidden Context, so it follows dispatched jobs; never `auth()` in a listener). `php artisan anthropic:usage --by=model|feature|connection|billable|day --days=30`. UUID billables: switch the migration to `nullableUuidMorphs`. `usage.iterations` (compaction, advisor, fallback) is summed. Prune with `Schedule::command('model:prune', ['--model' => [AnthropicRequest::class]])` (plain `model:prune` only scans `app/Models`). `UsageRecorded` fires for each billed call with the ledger on or off; under `Anthropic::fake()` only a batch's poll job dispatches it. A queue that's down, or a `UsageRecorded` listener that throws, on a call or a stream is reported and never fails it.

## Token budgets

`Anthropic::budget('user:'.$id)->perDay(200_000)->enforce()` (`perMinute`/`perHour`/`perDay`; `->counting('rate')` leaves cache reads out) charges every Messages call and batch after it, in the request or job and the jobs it dispatches, and refuses the next one with `Anthropic\Laravel\Exceptions\BudgetExceeded` before it's sent once used up; token counts pass. Several can be enforced at once (a minute and a day budget, a user's and a team's): a call is charged to all and refused when any is used up, and the same key and window enforced again replaces the earlier one. In a loop over users, `->during(fn () => ...)` holds only the callback's calls, then puts back what was enforced before (read a stream inside it). `BudgetExceeded` is a `TooManyRequestsHttpException`: a 429 with `Retry-After`, not reported, its message without the key (`$e->key` has it). Route: `->middleware('anthropic.budget:user,200000,day')` (tokens without `_`; `minute`, `hour` or `day`; `billed` or `rate`) answers 429 at the door or partway. Job: `new \Anthropic\Laravel\Queue\TokenBudget(Anthropic::budget('team:'.$id)->perDay(1_000_000))` releases the job (six hours at most per release, for SQS) before it runs or when it runs out partway (it re-runs from the top), throws on sync or a direct run, and puts the caller's budgets back after; give the job `retryUntil()` past the window, since each release is an attempt. A Claude job dispatched under a budget inherits it: without the middleware a refusal fails the job unreported, so give it `new TokenBudget()` (no budget of its own). `remaining()`, `exceeded()`, `availableIn()`, `charge($response->usage)`, `clear()`. Rate-limiter windows are fixed; calls in flight when it runs out go through. Under `Anthropic::fake()` nothing is charged or refused, except a batch poll job's results: `charge()` the budget in a test to use it up. A cache outage fails budgeted calls.

## Batches

50% of normal cost, up to 24 hours to complete. Each request needs a `custom_id` (your own string) and `params` matching a `messages()->create()` shape.

```php
Anthropic::batches()->create(['requests' => [
    ['custom_id' => 'r1', 'params' => [/* messages create params */]],
]]);
Anthropic::batches()->retrieve($id);
Anthropic::batches()->list(['limit' => 10]);
Anthropic::batches()->cancel($id);
Anthropic::batches()->delete($id); // only after ended
```

Three `processingStatus` values only: `in_progress`, `canceling`, `ended`. **Canceled batches end with `ended`, not `canceled`**. The per-request breakdown lives in `$batch->requestCounts->{processing, succeeded, errored, canceled, expired}`.

Send and handle a batch with `Anthropic::batch($requests)->then(fn (BatchResponse $batch) => ...)->catch(fn (Throwable $e) => ...)->onQueue('batches')->every(120)->dispatch()`: it creates the batch (and returns it, so store `$batch->id`), then a queued poll job (one per batch; it needs a worker, so on a real `sync`, `deferred` or `background` queue `dispatch()` throws before sending anything) releases itself until the batch ends, waiting `every()` seconds first and twice as long each time up to 15 minutes, dispatches a `BatchResultReceived` event per result (`$event->customId`, `$event->result['type']`, `$event->result['message']`), then `BatchEnded`, then runs `then()`. Handle results in a queued `BatchResultReceived` listener; `then()` gets the batch, not its results. Callbacks are serialized: no `$this`. Per connection: `Anthropic::connection('support')->batch(...)`; the job polls with the batch's `withApiKey()` key and `withOptions()` options, encrypted. `->timeout(600)` for a big results file; a timeout, or fewer results than the batch counted, fails the job (`catch()`) with some events already sent, so keep listeners idempotent (`updateOrCreate` by `customId`). `php artisan anthropic:batches {id?}` lists or shows them. In tests, queue the created batch, the ended batch and `BatchResultResponse::fake()`, then `Anthropic::assertBatched(fn (array $requests, string $connection) => ...)`. `$batch->isEnded()` (`canceling` hasn't), and `Anthropic::batches()->wait($id)` blocks until it ends (CLI only). Scheduled alternative: store the ID, check `retrieve($id)->isEnded()` from a scheduled closure.

Results stream JSONL; iterate rather than buffering:

```php
foreach (Anthropic::batches()->results($id) as $individual) {
    if ($individual->result->type === 'succeeded') {
        $message = $individual->result->message; // full CreateResponse shape
        // ...
    }
    if ($individual->result->type === 'errored') {
        Log::error('Batch request failed', [
            'custom_id' => $individual->customId,
            'type' => $individual->result->error->type,
            'request_id' => $individual->result->error->requestId, // can be null
        ]);
    }
}
```

## Files

Upload once, reference by `file_id` on later Messages calls. Good for repeated PDFs/images and for reading outputs the code execution tool or Skills produce. The Files API is GA: no beta header anywhere, Messages calls referencing a `file_id` included.

```php
$file = Anthropic::files()->upload(['file' => $request->file('pdf')]);   // its client name made API-safe, type detected by the API
$file = Anthropic::files()->uploadFromDisk('s3', 'contracts/a.pdf', ['expires_in_seconds' => 86400]);
$file = Anthropic::files()->uploadFromDisk('s3', 'prices.csv', contentType: 'text/plain'); // a CSV or Markdown file for a document block
foreach (Anthropic::files()->iterate() as $file) {}                       // GA pages: nextPage -> page
Anthropic::files()->downloadToDisk($fileId, 's3', 'out/chart.png');       // via a temp stream; only skills/code-execution outputs
Anthropic::files()->delete($fileId);
```

In plain PHP an upload is `Anthropic\ValueObjects\Upload::fromPath()`, `fromStream()` or `fromString()`, with its name (a bare `fopen()` of a temp file goes as `phpA1B2.tmp`). `AsAnthropicFile` casts a `file_id` column to an `AnthropicFile` (`id`, `block('document'|'image'|'container_upload')`, `metadata()`, `download()`, `downloadToDisk()`, `delete()`; set from a `FileResponse` or an ID, never one from request input, since a key reads its whole workspace; `:connection` argument). `php artisan anthropic:files:prune --days=30 [--dry-run] [--force]` deletes old files from the whole workspace. `after_id`/`before_id` still page through the old beta. `FileResponse` fields: `id`, `type`, `filename`, `mimeType`, `sizeBytes`, `createdAt`, `downloadable`, `expiresAt` (null when it doesn't expire), `scope`. Under `Anthropic::fake()` the download helpers answer from a queued string and record `download`.

Referencing a `file_id` in a Messages call needs no beta:

```php
Anthropic::messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 1024,
    'messages' => [[
        'role' => 'user',
        'content' => [
            ['type' => 'text', 'text' => 'Summarise this.'],
            ['type' => 'document', 'source' => ['type' => 'file', 'file_id' => $file->id]],
        ],
    ]],
]);
```

Block pairing: PDFs and plain text go into `document` blocks; images (`image/jpeg|png|gif|webp`) go into `image` blocks; code execution inputs (CSV, XLSX, JSON, etc.) go into `container_upload` blocks.

User-uploaded files are NOT downloadable (`downloadable: false`). `download()` only works on files produced by Skills or code execution; calling it on a user upload throws `ErrorException` with type `invalid_request_error`.

Typical Laravel pattern: keep the ID in a column cast with `AsAnthropicFile`; when done, `$model->column->delete()` and null the column. `downloadToDisk()` writes an output to any disk, S3 included.

If `files-api-2025-04-14` is still in `config('anthropic.beta')`, take it out: with it the Files calls keep the beta's shapes and `expiresAt` stays null.

Rate limit: ~500 Files calls per minute. Throttle with `RateLimiter::for('anthropic-files', fn () => Limit::perMinute(450))` and a `RateLimited('anthropic-files')` middleware on the job.

## Skills

Custom skills are GA (no beta; take `skills-2025-10-02` out of `config('anthropic.beta')`, or the responses can't read the beta shapes).

```php
// php artisan anthropic:skills:push resources/skills/refunds [--skill=skill_...] [--display-name=] [--disk=s3]
$skill = Anthropic::skills()->createFromDisk('s3', 'skills/refunds');            // files named refunds/SKILL.md, ..., opened lazily
Anthropic::skills()->createVersionFromDisk($skill->id, 's3', 'skills/refunds');  // a whole snapshot, same SKILL.md name
Anthropic::skills()->create(['files' => Upload::fromDirectory(resource_path('skills/refunds'))]);
Anthropic::skills()->versions()->retrieve($skillId);                             // 'latest' by default
Anthropic::skills()->versions()->download($skillId, $versionId);                 // zip; a version ID, never 'latest'
```

Use one in Messages with `'container' => ['skills' => [['type' => 'custom', 'skill_id' => $id, 'version' => 'latest']]]` and the `code_execution_20250825` tool. `SkillResponse`: `id`, `displayName`, `latestVersionId`, `source->type`; `SkillVersionResponse`: `id`, `skillId`, `name`, `description`. Deleting a skill deletes its versions; its only version can't be deleted alone. The fake records `Anthropic\Resources\Skills` and `Anthropic\Resources\SkillVersions`.

## User profiles

For a platform serving its own customers: one profile per customer (`Anthropic::userProfiles()->create([...])`, not idempotent; `access_type` `passthrough` for a resold company), its `uprof_` ID stored on the user, and every request for them sent through `Anthropic::withOptions(['user_profile_id' => $id])` (the `anthropic-user-profile-id` header, the body's `user_profile_id` on the Bedrock drivers; batches and token counting too; a null ID throws, so create the profile first). A customer who linked their Claude organization pays with `'billing_policy' => ['type' => 'billing_policy', 'bill_to' => 'user_profile']` and the `user-profiles-billing-2026-10-01` beta; a 402 or 403 with an error code says when they can't. `retrieve()` gives `enforcementStatus` (`unrestricted|pending|restricted|banned`) and `enforcementActions`; `iterate(['enforcement_status' => ['restricted', 'banned']])` walks short filtered pages. `update()` merges `metadata`; `createActionUrl($id, ['action' => ['type' => 'enroll_end_user']])` (`createEnrollmentUrl($id)` on Claude Platform on AWS, where the enforcement fields can read `unrestricted` while a ban is open).

## Managed Agents

Anthropic runs the loop and a sandbox, for tasks too long for a worker. Beta header sent for you; the Claude API, `aws` and `google-cloud` drivers only.

```php
$environment = Anthropic::environments()->create(['name' => 'reports', 'config' => ['type' => 'cloud', 'networking' => ['type' => 'limited', 'allowed_hosts' => []]]]);
$agent = Anthropic::agents()->create(['name' => 'Report writer', 'model' => 'claude-opus-5-6', 'system' => $prompt, 'tools' => [['type' => 'agent_toolset_20260401']]]);

$session = Anthropic::sessions()->create([
    'agent' => $agentId,               // or ['type' => 'agent', 'id' => ..., 'version' => 1]
    'environment_id' => $environmentId,
    'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '200', 'currency' => 'USD']], // whole cents as text; added only at create
    'resources' => [['type' => 'file', 'file_id' => $fileId, 'mount_path' => '/sales.csv']],       // at /mnt/session/uploads/sales.csv
    'initial_events' => [['type' => 'user.message', 'content' => [['type' => 'text', 'text' => $task]]]],
]);
```

Create the agent and the environment once (a command, their IDs in config), a session per task, its ID on a model. `update()` on an agent makes a new version; `null` clears a field; `tools`, `mcp_servers` and `skills` are replaced whole, so read, change and send back `$agent->tools` with each custom tool's `permission_policy`. A custom tool here is `['type' => 'custom', 'name', 'description', 'input_schema', 'permission_policy']`, which `toAgentTool()` gives: `strict`, `cache_control` and `$ref` are refused. `status` is `idle|running|rescheduling|terminated`; `idle` can also mean at budget (raise or remove it with `update()`) or waiting for an answer, `terminated` a failure. Take the end from the `session.status_idled` and `session.status_terminated` webhooks (`$event->data->id`; none on `google-cloud`, poll `retrieve()` there), then walk the outputs written to `/mnt/session/outputs/` with `Anthropic::files()->iterate(['scope_id' => $sessionId, 'betas' => ['managed-agents-2026-04-01']])`, skipping files whose `downloadable` is false (the ones you mounted). `allow_package_managers` also opens GitHub and the public registries. `$session->usage->listCost->amount` is the cost in cents. A `running` session can't be archived or deleted (send `user.interrupt`, wait for `idle`); agents are archived, never deleted. The fake records `Anthropic\Resources\Agents`, `AgentVersions`, `Environments`, `Sessions`, `SessionResources` and `SessionEvents`.

```php
// in a queued job: $tries = 1 (another try sends again), $timeout for the whole turn, the queue's retry_after above it
foreach (Anthropic::sessions()->events()->follow($sessionId, ['event_deltas' => ['agent.message']], send: [
    ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => $question]]],
]) as $event) {
    // event_delta: $event->eventId, $event->text() (a piece); agent.message: $event->id, $event->text() (whole, store this one)
    if ($event->type === 'session.status_idle' && $event->stopReason !== 'requires_action') {
        break; // end_turn|budget_reached|retries_exhausted|refusal
    }
}
```

`events()` also has `send($id, ['events' => [...]])`, `iterate($id, ['types' => [...]])` for the history and `stream($id)` (one connection, open it before sending). Without `send`, `follow()` starts with the whole history. Pass the message to `follow()` rather than calling `send()` first, which loses the first previews. The loop ends by itself only with the session, so `break` at the idle. Your message is the loop's first event: in a session that may be busy, skip everything until the event with that ID has a `processedAt`, which can be its first time. Wrap broadcasts in `rescue()`, since an exception ends the job and loses the reply.

The agent's custom tools run in the app. Define each as an invokable class, give the agent `Anthropic::tool(FindOrder::class)->toAgentTool()` (`toAgentTool('always_ask')` when a person must decide), and dispatch the job after every message you send, every decision and every `finish()`:

```php
use Anthropic\Laravel\Sessions\RunSessionTools;

RunSessionTools::dispatch($sessionId, [FindOrder::class]); // needs a worker; no chain, batch or SQS FIFO; sync runs it whole

class RunTicketTools extends RunSessionTools // for tools that need the app's own records: never trust an ID Claude writes
{
    public ?int $timeout = 120; // twice the slowest tool, below the queue's retry_after

    public function __construct(public Ticket $ticket) { parent::__construct($ticket->claude_session_id); }

    public function tools(): array { return [new FindOrder($this->ticket->customer)]; }

    public function confirm(SessionEvent $call): bool|string|null { return $this->ticket->approvals()->firstWhere('call_id', $call->id)?->approved; } // cast it to boolean; null: undecided
}
```

It looks every 5 to 30 seconds until the agent's turn ends, holding no worker between looks. Events in `Anthropic\Laravel\Events`: `ToolCalled` (with `sessionId`), `SessionCallWaiting` (a call needs a person when `needsConfirmation`, else a tool the job lacks: ask, save the answer, dispatch again) and `SessionToolsEnded` (`endedBy` `idle|requires_action|terminated|timeout|failed`; `timeout` means dispatch again). Never answer `true` in `confirm()` by default. Calls run once by a record in the cache: set `ANTHROPIC_SESSION_TOOLS_STORE` to a store that deploys (`optimize:clear`) don't empty. Long work: return a `ToolRunning`, take a `ToolCall $call` parameter (`$call->sessionId`, `$call->id`), and call `Anthropic::sessions()->events()->finish($sessionId, $callId, $output)` from the job that ends it, with a `ToolError` when it failed. Inside a `follow()` loop use `$runner = Anthropic::sessions()->events()->toolRunner($sessionId, [FindOrder::class])` and `retry(5, fn () => $runner->runWaiting($event), 2000)` for each event (it throws when the API can't be reached), going on past a `requires_action` idle. Don't answer calls by hand.
In tests: give the job a history with a call and its `requires_action` idle through `respondTo([SessionEvents::class, 'list'], SessionEventListResponse::fake(['data' => [...]]))` and assert on `send`; for `follow()`, `Anthropic::fake()->respondTo([SessionEvents::class, 'stream'], fn () => SessionEventStream::fake([...events]))`.

## Webhooks

`ANTHROPIC_WEBHOOK_SIGNING_KEY=whsec_...` (the endpoint's secret from the Console), then `Route::anthropicWebhooks();` (POST `anthropic/webhooks`, no CSRF, named `anthropic.webhooks`) verifies each delivery (400 when forged or older than five minutes, the reason logged as a warning once a minute; a missing key throws; a signed one that isn't an event is reported and gets a 204) and dispatches `Anthropic\Laravel\Events\WebhookReceived` with `->event` (`id`, `createdAt`, `data->type`, `data->id` (the resource's), `data->enforcementActionId`, ...). Events carry IDs only: queue the listener and fetch the resource (`Anthropic::userProfiles()->retrieve($event->data->id)`); a retry repeats `$event->id`, so a listener that must act once stores a cache key with its own class name and that ID after the work, never before it. `anthropic.webhook` middleware for a route of your own (the event in `$request->attributes->get(WebhookEvent::class)`). Tests: `uses(InteractsWithAnthropicWebhooks::class)` and `$this->postAnthropicWebhook([...])`. Several endpoints: comma-separate their secrets in the key (no spaces). Verifying elsewhere: put the `anthropic.webhook` middleware on the route, never `\Anthropic::webhook()` (it reads the process environment, which a cached config never loads, and takes one secret) and not the facade (it has no `webhook()`).

## OAuth credentials

Without `api_key` or `auth_token`, the client takes workload identity federation (the `federation` block: `ANTHROPIC_FEDERATION_RULE_ID`, `ANTHROPIC_ORGANIZATION_ID`, and `ANTHROPIC_IDENTITY_TOKEN_FILE` or `ANTHROPIC_IDENTITY_TOKEN`; `ANTHROPIC_SERVICE_ACCOUNT_ID` optional; `workspace_id` scoping the token) or a profile (`ANTHROPIC_PROFILE`); a key or token wins, and laravel/ai's key never does over them. A federation token is exchanged on the first request and kept in the app's cache (encrypted; `token_store`, `ANTHROPIC_TOKEN_STORE`, names a store other than the default, which a database store inside your transactions needs) until it nears its expiry, one worker exchanging at a time, connections with the same settings sharing it (another workspace needs an identity token of its own); a refused exchange throws `Anthropic\Exceptions\OAuthException` (status 0 when it got no answer, not retried). The exchange never goes through Laravel's HTTP client (Telescope never records it).

## Cloud platforms

A named connection's `driver` sends `Anthropic::connection('name')` to a platform: `foundry` (`api_key`, `auth_token` or `token_provider`; `resource` or `base_url`), `aws` (Claude Platform on AWS: `workspace_id`, `region`), `bedrock-mantle` (Claude in Amazon Bedrock, models `anthropic.claude-...`) and `bedrock` (InvokeModel, models `global.anthropic.claude-...`) with `region`, `google-cloud` (Anthropic managed: `project`, `workspace_id`, `location`) and `vertex` (Google managed: `region`, `project`). The AWS three take `api_key` or sign with `aws_access_key_id`/`aws_secret_access_key`/`aws_session_token`/`aws_profile` or the default chain (needs `composer require aws/aws-sdk-php`); the Google two take `token_provider` or `google/auth`'s application default credentials. No connection inherits the top-level `api_key`, `auth_token`, `workspace_id`, `base_url`, `headers` or `fallback_models`, and a `bedrock` one not `api_version` either (Claude 4.6 and earlier refuse the newer versions there). `token_provider` is an invokable class name (never a closure: config caching), called on every request and retry, so it caches the token for a little less than its `expires_in`. Foundry: `model` is the deployment's name, no Models API, batches, Admin API or user profiles. AWS: no user profile action URLs. `vertex`: `region` `global`, `us` or `eu` for models after Claude Sonnet 4.6. `bedrock` and `vertex`: Messages and token counting only. No message threads on them or on `bedrock-mantle` (the tool runner goes on unthreaded). `$response->meta()->requestId` falls back to the platform's request ID; Foundry's `apim-request-id` is in `->custom->headers['apim-request-id']`.

## Error handling

Exception hierarchy:

```
ErrorException          (any 4xx/5xx API response, or an error mid-stream)
├── BadRequestException (400), AuthenticationException (401), BillingException (402),
│   PermissionDeniedException (403), NotFoundException (404), ConflictException (409),
│   RequestTooLargeException (413), UnprocessableEntityException (422)
├── RateLimitException  (HTTP 429)
├── InternalServerException (500, other 5xx), ApiTimeoutException (504)
└── OverloadedException (529)
TransporterException    (network, DNS, connection)
└── ConnectionException
    └── TimeoutException (your HTTP client gave up; a 504 from the API is ApiTimeoutException)
UnserializableResponse  (a 2xx response that wasn't valid JSON)
OAuthException          (OAuth credentials and Google Cloud: a refused token; `$statusCode` 0 for no answer)
UnsafeFileException     (a profile's file others can change or read)
ApiKeyIsMissing         (Laravel wrapper; config-time)
```

On `ErrorException`: `$e->getMessage()`, `$e->getErrorType()` (e.g., `'invalid_request_error'`, `'rate_limit_error'`, `'overloaded_error'`), `$e->getStatusCode()`, `$e->getErrorCode()` (`'enforced_spend_limit_reached'`, `'image_dimensions_too_large'`; null on most), `$e->getRequestId()`, `$e->getErrorDetails()`, `$e->getRetryAfter()` (seconds), `$e->response` (PSR-7). A mid-stream error throws the subclass of its error type (status 200). `$e->context()` returns `anthropic_request_id`, `status`, `type`, `retry_after` and `error_code` (only those known), which Laravel's exception handler, Sentry and Flare add to the report on their own: don't copy them into `Log` calls by hand.

Catch the specific subclass first, since `RateLimitException extends ErrorException`:

```php
try {
    Anthropic::messages()->create([...]);
} catch (RateLimitException $e) {
    sleep($e->getRetryAfter() ?? 60);
} catch (ErrorException $e) {
    // other API errors
} catch (TransporterException $e) {
    // network failure; original in getPrevious()
}
```

### Queue retry pattern

Release the job on rate limits and 529 overloads instead of throwing. Overload errors are expected during peak and shouldn't page an on-call engineer. Catch `OverloadedException` (or check `getErrorType()`), never `getStatusCode()`: one that arrives mid-stream carries status 200 and is still an `OverloadedException`. Fail the job on the spend-cap 429: retrying won't help.

```php
class AskClaudeJob implements ShouldQueue {
    use \Illuminate\Foundation\Queue\Queueable;

    public $tries = 5;
    public $backoff = [10, 30, 60, 120, 300];

    public function handle(): void {
        try {
            // the job does its own waiting, so the client doesn't retry
            Anthropic::withOptions(['max_retries' => 0])->messages()->create([...]);
        } catch (RateLimitException $e) {
            if ($e->getErrorCode() === 'enforced_spend_limit_reached') {
                $this->fail($e); // the monthly spend cap carries no Retry-After
                return;
            }
            $this->release($e->getRetryAfter() ?? 60);
            return;
        } catch (\Anthropic\Exceptions\OverloadedException $e) {
            $this->release(30);
            return;
        }
    }
}
```

### Silencing noise

Drop specific errors from the error tracker via `bootstrap/app.php`:

```php
->withExceptions(function (Exceptions $exceptions) {
    $exceptions->dontReport(\Anthropic\Exceptions\OverloadedException::class);
})
```

When the class alone isn't enough, a `reportable` callback returning `false` stops default reporting.

For the full HTTP status code table and the underlying transport details, fetch `/mozex/anthropic-laravel` or `/mozex/anthropic-php` via Context7 or the docs site.

## Meta information

`$response->meta()`, `$stream->meta()`, `$results->meta()` all return `MetaInformation`:

```php
$meta = $response->meta();
$meta->requestId;                                 // log this with every request
$meta->requestLimit->limit / ->remaining / ->reset;  // ISO 8601
$meta->tokenLimit->...;
$meta->inputTokenLimit->...;
$meta->outputTokenLimit->...;
$meta->priorityInputTokenLimit?->...;   // null unless on Priority Tier
$meta->priorityOutputTokenLimit?->...;
$meta->fastInputTokenLimit?->...;       // null unless the request used fast mode
$meta->fastOutputTokenLimit?->...;
$meta->organizationId;
$meta->workspaceId;
$meta->retryAfter;                      // seconds; sent with 429s, so read it with $e->getRetryAfter()
```

Throttle before you hit 429 by stashing a cache flag when remaining drops low:

```php
if ($meta->requestLimit->remaining < 10) {
    Cache::put('anthropic.throttle', true, Carbon::parse($meta->requestLimit->reset));
}
```

Include `requestId` in log context on every response; it's what Anthropic support will ask for.

## Testing

`Anthropic::fake()` replaces the client on the Facade and binds the fake as `Anthropic\Contracts\ClientContract`, so constructor-injected code picks it up too. Type-hint `ClientContract`, never `Anthropic\Client`: the fake isn't a `Client`, so resolving a dependency typed with the class after `fake()` throws a `TypeError`.

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;

Anthropic::fake([
    CreateResponse::fake(['content' => [['type' => 'text', 'text' => 'Paris.']]]),
]);

// run code...

Anthropic::assertSent(Messages::class, function (string $method, array $parameters): bool {
    return $method === 'create' && $parameters['model'] === 'claude-sonnet-5-6';
});
```

Every response class has `::fake()` with sensible defaults. Overrides merge recursively, so you can change one nested field without rewriting the parent; a nested item with a different `type` (a `tool_use` block over the default `text` block) replaces it instead. Pass exceptions as fakes to test error branches, built with the subclass's `fake()` (`\Anthropic\Exceptions\OverloadedException::fake()`; `RateLimitException::fake(headers: ['retry-after' => '30'])`; `RateLimitException::fake(['details' => ['error_code' => 'enforced_spend_limit_reached']])`; `ConnectionException::fake()`, `TimeoutException::fake()`): a plain `ErrorException` doesn't reach a `catch (OverloadedException $e)`.

Assertions: `Anthropic::assertSent($resource, $callbackOrCount)`, `assertSentTimes($resource, $n, $callback)`, `assertSentInOrder([[Models::class, 'retrieve'], Messages::class])` (every call, in order), `assertNotSent`, `assertNothingSent`, `sent($resource)` (the `TestRequest`s). Also resource-level: `Anthropic::messages()->assertSent(...)`. Under Pest: `expect($fake)->toHaveSent(...)` on the fake `Anthropic::fake()` returned. An `Anthropic::fake()` with no responses answers every call with its method's default fake; `->preventStrayRequests()` makes an unanswered call throw; `->respondTo([Models::class, 'retrieve'], RetrieveResponse::fake())` answers matching calls ahead of the queue (a closure for a stream).

Test queued jobs with `$job::dispatchSync()` plus `Anthropic::fake()`.

`iterate()` on the fake takes one queued list fake per page: `ListResponse::fake(['has_more' => true, 'last_id' => '...'])`, then `ListResponse::fake()`, whose `has_more` is false. A page that says there's more without a new cursor throws a `RuntimeException`, real or faked.

Stream fakes: `CreateStreamedResponse::fake(CreateResponse::fake([...]))` streams the events the API would for that response, or pass a list of event arrays; `BatchResultResponse::fake([['custom_id' => 'req-1', 'result' => ['type' => 'succeeded', 'message' => CreateResponse::fake()->toArray()]]])` for batch results. `Anthropic\Testing\Blocks::text()`, `toolUse()`, `thinking()`, `serverToolUse()`, `webSearchToolResult()` build content blocks. `Anthropic::record(base_path('tests/cassettes/x.json'))` records the default connection's real calls (the facade and an injected `ClientContract`, not `connection()` or `withApiKey()`) once and replays them after, with no HTTP call or key (`record: true` to record again; one cassette per test, since a replay matches method and path only; no `assertSent()` on a recorded run). Running out of queued fakes throws "No fake responses left", naming the call; a queued response that doesn't fit the method throws too. Use `$fake->addResponses([...])` to add mid-test.

For the full list of fake response classes (`Messages\CountTokensResponse`, `Batches\BatchResultResponse`, `Models\ListResponse`, etc.), streams faked from a `CreateResponse` or from events, and recursive-merge semantics for nested overrides, fetch `/mozex/anthropic-laravel` via Context7 or the docs site.

## Connections and tenants

The facade's root is `Anthropic\Laravel\AnthropicManager`; unknown calls go to the default connection (the top-level config). `Anthropic::connection('support')` resolves a named connection from `connections` (a shallow merge over the top level, cached; a connection that sets a credential (`api_key`, `auth_token`, `profile` or `federation`) inherits none of them, and one without any throws; `Anthropic::forgetConnection()` after a runtime config change; workers and Octane forget them between jobs and requests). The default connection is the container's singleton and keeps the config it was built with: for a key that changes per job, use `withApiKey()` or a named connection. `Anthropic::withApiKey($tenantKey)` builds a client of the default settings with that key (without the default `workspace_id`) on every call, never cached: use it for per-tenant keys. `Anthropic::organization()`, `enterprise()`, `compliance()` use `admin_key` (`ANTHROPIC_ADMIN_KEY`, in the published config), `enterprise_key`, `compliance_key` (Bearer; the app adds those two to `config/anthropic.php`); they share this package's `base_url` (never laravel/ai's URL) and headers but not the default's `workspace_id`, and `connections` can't reuse their names. `Anthropic::organization()` is the Admin API resource itself, as the SDKs' `client.organization`: `retrieve()`, `users()` (`list`, `retrieve`, `update`, `remove`), `invites()` (`list`, `create`, `retrieve`, `delete`), `apiKeys()` (`list`, `retrieve`, `update`; `workspaceId()` reads `scope`), `rateLimits()->list()`, `workspaces()` (`list`, `create`, `retrieve`, `update`, `archive`; `members()` and `rateLimits()` take the workspace ID first: `members()->add($workspaceId, [...])`), `analytics()->usage()` and `->cost()` (`list`/`iterate` with `starting_at`, `group_by`, `time_bucket_width`; the beta header added; cost amounts are decimal strings of cents), the legacy `usageReport()` and `costReport()`, `externalKeys()` (`create`, `list`, `retrieve`, `update`, `delete`, `validate`; `validate()` can take up to 30 seconds, as long as the default `request_timeout`, so give it a connection with more), `complianceSettings()` (`retrieve`, `update`), each list with `iterate()`; a `workspaces()->create()` isn't safe to repeat (look for a tag of your own first; a 503 `workspace_created_incomplete` made it, its ID in `getErrorDetails()['workspace_id']`); service accounts and `federation()` (`issuers()`, `rules()`) take an `org:admin` OAuth token, never the admin key, so they go through a named connection with a `federation` block or an `ant` profile; `php artisan anthropic:usage --organization` and `anthropic:cost` sum the analytics API (31 days at most, `--by` model, workspace, api_key, product or day), and `Anthropic\Laravel\Notifications\UsageDigest::lastDays(7)` is a mail digest to schedule; for raw Admin requests or `api_version` `2026-10-21`, a named connection holding the admin key (`'workspace_id' => null`). Type-hint `ClientContract` for the default client, `AnthropicManager` for connections. `Anthropic::fake()` answers every connection; `$fake->assertSentOn('support', Messages::class)` checks which one a call used (an injected `ClientContract` and `withApiKey()` count as `default`; `assertNotSentOn()` and a count form exist too). When this package's config has no credential (no key, token, profile or federation block; unpublished, say) and laravel/ai has an Anthropic key, the default connection uses `config('ai.providers.anthropic.key')` and its `url`.

## Diagnostics

`php artisan anthropic:doctor [--connection=name] [--offline]` checks the credential, one models-list call (no tokens), the default queue's (and Horizon's queues') `retry_after` against `request_timeout × (max_retries + 1) × (1 + fallback models)` plus the backoff (other queues only warn; a `request_timeout` of 0 fails; a Horizon supervisor `timeout` below it warns), the `fallback_models` lifecycle (retired fails; deprecated warns, overdue included) and warns on Livewire with Octane; any failure exits non-zero, and `--offline` without a key only warns about it. `php artisan about --only=anthropic` lists the versions, the credential's kind (never its value) and what the default client sends. `$client->settings()` on an `Anthropic\Client` returns the base URI, API version, betas, workspace and retries (its timeouts are null here, since the package builds its own Guzzle client: read `config('anthropic.request_timeout')`). A model's `isRetired()` and `isRetiring()` read `lifecycle` (the API's retirement signal: a deprecated model past its date is overdue, `isRetirementOverdue()`, not retired), and `retirementDate()` parses `retiresAt`. Never call the API from `/up`: record the last `ResponseReceived` and check its age in a `DiagnosingHealth` listener.

## Raw requests

For an endpoint the package has no method for yet, `Anthropic::request('GET', 'skills', ['limit' => 100])` returns a `RawResponse` (`->status`, `->data` decoded from JSON or the body's text, `->meta()`); it doesn't follow `next_page`, so pass it back as `page` yourself. GET and DELETE send the parameters in the query, POST and PUT in a JSON body, and `betas` becomes the `anthropic-beta` header; the path works with or without `/v1`. The config, retries and `withOptions()` apply, and errors throw the usual exceptions. Fake it with `RawResponse::fake($body, status: 204)`, which takes the whole body, not overrides, and assert with `Anthropic::assertSent(\Anthropic\Resources\Raw::class, fn (string $method, string $httpMethod, string $path) => ...)`; the fake records the path as passed.

## Direct SDK factory (rare)

Only when you need a custom HTTP client, headers, or stream handler (the API version, base URL, retries, refusal fallback and Guzzle middleware have config keys):

```php
$client = \Anthropic::factory() // the PHP client's class, not the facade
    ->withConfig(['api_key' => config('anthropic.api_key'), 'auth_token' => config('anthropic.auth_token')]) // the token only without a key
    ->withApiVersion('2026-10-21')
    ->withBaseUri('proxy.example.com/v1') // the full API root, /v1 included
    ->withHttpClient(new \GuzzleHttp\Client(['timeout' => 120]))
    ->withHttpHeader('X-Custom', 'value')
    ->withQueryParam('region', 'eu')
    ->withStreamHandler($handler) // required for PSR-18 clients other than Guzzle / Symfony
    ->make();
```

To use this as the app-wide client, wrap it in `$this->app->extend(\Anthropic\Contracts\ClientContract::class, fn () => \Anthropic::factory()->...->make())` in a service provider's `register()`. Don't use `singleton()` or `instance()`: the package's provider is deferred and registers its own binding over them when it loads; an extender survives, and `Anthropic::fake()` still wins in tests.
