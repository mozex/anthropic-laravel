# Upgrading

## To 1.19.0

This release requires `mozex/anthropic-php` 1.19. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1190) as well.

### Connections Gain agents(), environments() And sessions()

**Likelihood Of Impact: Very Low**

`Anthropic::agents()` and `Anthropic::environments()` return the client's resources for Claude Managed Agents, and `Anthropic::sessions()` returns this package's own, around the client's. A `Connection` subclass that declares one of the three with another signature no longer loads.

### A New Config Key

**Likelihood Of Impact: Very Low**

`session_tools.store` names the cache store that keeps which of a Managed Agents session's tool calls ran. Without it in a `config/anthropic.php` you published earlier, that's the default store. To choose another, add `'session_tools' => ['store' => env('ANTHROPIC_SESSION_TOOLS_STORE')]` to it.

## To 1.18.0

This release requires `mozex/anthropic-php` 1.18. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1180) as well.

### A New Config Key

**Likelihood Of Impact: Low**

`max_resumes` (`ANTHROPIC_MAX_RESUMES`) finishes a Messages turn that stopped early, and is off by default. To use it with a `config/anthropic.php` you published earlier, add `'max_resumes' => env('ANTHROPIC_MAX_RESUMES', 0)` to it. A connection can't have both it and `fallback_models`.

### A New Migration For Async Tools

**Likelihood Of Impact: Low**

Tools that run on in a queued job report to a stored conversation through a new table, `anthropic_conversation_results`. If you published the conversations' migration before and want to use them, run `php artisan vendor:publish --tag=anthropic-conversation-results-migration` and migrate. Publishing `anthropic-conversation-migrations` again would copy the old migration under a new date. Without the table everything else works as before.

`Conversation` has new methods for it: `finish()`, `progress()`, `runningCalls()` and `continueRun()`. A subclass of yours with a method of one of those names needs another name for it.

### A Cut Tool Call In toVercelStream()

**Likelihood Of Impact: Very Low**

A tool call that was cut partway through its input, at `max_tokens` for example, no longer sends a `tool-input-available` part. It went out with an empty input, which a client-side tool then ran on.

## To 1.17.0

This release requires `mozex/anthropic-php` 1.17. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1170) as well.

### Nullable Fields Of Rules Are Asked For

**Likelihood Of Impact: Medium**

With a rules array, `structured()` asks Claude for every `nullable` field, with `null` for one it has nothing for, where Claude could leave the field out even when your input had its value. So `validated()` can hold a key with `null` that used to be missing: `$data['seats'] ?? 1` reads the same, `array_key_exists('seats', $data)` doesn't. `sometimes|nullable` keeps a field optional. A nullable parameter of a class is asked for too, as the client's notes say.

Other rules changed with it, in a tool's `input_schema` too. A `sometimes|required` field is optional, as Laravel reads it, where Claude was always asked for it, so `validated()` can miss a key it always had: drop `sometimes` if your code reads the key without checking. A field with `accepted`, `declined` or `present` is required, since Laravel fails data without it, unless it's `sometimes`; so a call that leaves one out is answered with an error. `declined` makes a field no other rule types a boolean that's `false`. `required|array` and `filled|array` ask for one item at least. And a `nullable` field with `in:`, `Rule::in()` or `Rule::enum()`, or a `->nullable()->enum([...])` of the schema builder, works, where the API answered it with a 400.

### The Files Beta Comes Out Of Your Config

**Likelihood Of Impact: Medium**

The Files API is generally available. If you put `files-api-2025-04-14` in `config('anthropic.beta')` or `ANTHROPIC_BETA`, as earlier versions of these docs said, take it out: with it, the Files calls keep the beta's shapes, and `expiresAt` stays `null`.

### New Config Keys

**Likelihood Of Impact: Low**

The published config gains `admin_key`, `profile`, `profile_directory`, `federation`, `token_store`, `conversations` and `webhooks`. A config you published earlier lacks them, and a variable such as `ANTHROPIC_ADMIN_KEY` or `ANTHROPIC_WEBHOOK_SIGNING_KEY` does nothing until you add its line; `php artisan anthropic:install` names the keys your file lacks.

If your app runs on laravel/ai's key, look at its environment before you add `profile` and `federation`, or publish the config for the first time. A profile or a federation block comes before laravel/ai's key, so a server that sets `ANTHROPIC_PROFILE` for another tool sends your requests with that login, and one that sets only some of the federation variables, such as `ANTHROPIC_ORGANIZATION_ID`, gets an `ApiKeyIsMissing` exception that names the rest. Leave out the lines you don't use.

### Connections No Longer Inherit A Top-Level driver

**Likelihood Of Impact: Low**

A named connection without a `driver` used to take one set at the top level of `config/anthropic.php`. It now goes to the Claude API. If you registered a driver with `Anthropic::extend()` and named it at the top level, name it in each connection that uses it.

### Anthropic::organization() Returns The Admin API

**Likelihood Of Impact: Low**

`Anthropic::organization()` returns the admin key's Admin API resource, `Anthropic\Contracts\Resources\OrganizationContract`, instead of a client: `Anthropic::organization()->users()->list()`, as the official SDKs read. Code that called `request()`, `withOptions()` or another client method on it moves to a named connection holding the admin key:

```php
'connections' => [
    'admin' => ['api_key' => env('ANTHROPIC_ADMIN_KEY'), 'workspace_id' => null],
],
```

`Anthropic::connection('admin')->request('GET', 'organizations/users')` then works as before, and a test's `assertSentOn('organization', ...)` for such a call names `admin` instead. A property or parameter typed `ClientContract` that takes `Anthropic::organization()` throws a `TypeError`: type it `OrganizationContract`. An `AnthropicManager` subclass that declares `organization(): ClientContract` no longer loads.

### organization(), enterprise() And compliance() Never Follow laravel/ai's URL

**Likelihood Of Impact: Low**

In an app that runs on laravel/ai's key, the clients with keys of their own (`admin_key`, `enterprise_key`, `compliance_key`) went to laravel/ai's `url` too, which could hand an organization's key to a gateway. They now go to the API, or to this package's `base_url` when you set one. If your gateway serves the Admin API, set `ANTHROPIC_BASE_URL`.

### Anthropic::files() Returns The Package's Own Resource

**Likelihood Of Impact: Low**

`Anthropic::files()` and a connection's `files()` return `Anthropic\Laravel\Resources\Files`, which implements `FilesContract` and passes every call to the client's resource, as `messages()` and `models()` already did. Code typed against `FilesContract` keeps working. A check like `instanceof Anthropic\Resources\Files`, or `instanceof FilesTestResource` under the fake, is now false, and a parameter or property typed with either class throws a `TypeError`: type it `FilesContract`, and assert on the fake with `Anthropic::assertSent()`. A `Connection` subclass that declares `files()` returning `FilesContract` no longer loads.

### structured() Tries A Failed Schema And A Paused Turn Again

**Likelihood Of Impact: Low**

`Anthropic::messages()->structured()` sends the request again, unchanged, when the reply stops with `schema_enforcement_failed` (new on models later than Claude 5.5), out of its `retries`, and resumes a turn Claude paused for a server tool, up to five times. Each is a billed call. A paused turn used to throw at once.

### A Stream That Fails Is Closed, And toTextStream() Reports One Cut Off

**Likelihood Of Impact: Low**

`toEventStream()`, `toTextStream()`, `toVercelStream()`, `broadcastTo()` and the Livewire trait close a stream that failed, one of your callbacks' exceptions included, so the connection doesn't stay open behind an exception you caught. `toTextStream()` also reports a stream that ends before the message does, which it used to end without a word.

### ThrottlesAnthropic Releases A Job Whose Stream Went Silent

**Likelihood Of Impact: Low**

A stream that sends nothing for twice the request timeout throws a `TimeoutException`, so `ThrottlesAnthropic` releases the job as it does for any request without an answer. It used to throw a `RuntimeException`, which counted against `$maxExceptions`. A release doesn't, and each run may be billed, so a job whose model thinks in silence for longer than that needs a higher `request_timeout`, or a short `retryUntil()`.

### A Batch With Missing Results Fails Its Poll Job

**Likelihood Of Impact: Low**

The API sends no length with a batch's results, so a download cut off at the end of a line looked complete, and `then()` ran on part of the answers. The poll job now compares what it read with the batch's counts, and fails with a `RuntimeException`, which `catch()` gets, when some are missing. Under `Anthropic::fake()` nothing is compared, so those tests keep working. A test that answers with `Http::fake()` needs `request_counts` that match its result lines.

### Events Leave Out More Of What Could Hold A Secret

**Likelihood Of Impact: Low**

The message of `RequestFailed` and of Laravel's `ConnectionFailed` has the URL without its query and user info, where a gateway key may ride. The `ConnectionException` that `ConnectionFailed` carries no longer has a previous exception or a trace, which held the request as sent, and Laravel's `ResponseReceived` has no `Set-Cookie`. The exception your own code catches is unchanged.

In the events and Telescope, text or a number under `access_token`, `refresh_token`, `client_secret`, `secret_value` or `signing_secret` reads `********`, as `authorization_token` already did, wherever it sits: a tool call's `input` with a field of that name too. So do the `url` of a user profile's enrollment or action link, a vault's bearer token and a work item's secret. A listener that needs such a value takes it from the response your own code gets.

### Context Counts Every Iteration's Tokens

**Likelihood Of Impact: Low**

With `ANTHROPIC_CONTEXT=true`, `anthropic_input_tokens` and `anthropic_output_tokens` sum a call's `usage.iterations` (compaction, the advisor, a fallback), as the usage ledger does, where they held only the last answer's. They're higher for such a call and the same for any other.

### anthropic:install Publishes Only The Config

**Likelihood Of Impact: Low**

`php artisan anthropic:install` used to publish the usage ledger's migration beside the config. It now publishes the config alone, and each migration has its own tag: `anthropic-migrations` for the ledger, `anthropic-conversation-migrations` for stored conversations. A script that runs `vendor:publish` with this package's `--provider` publishes both, so your next `migrate` creates the conversation tables too: pass `--tag=anthropic-config` for the config alone.

### The Messages Resource Gains thread() And toolRunner()

**Likelihood Of Impact: Low**

`Anthropic::messages()` gains `thread()`, which starts a message thread, and `toolRunner()`, which runs the tool loop. A subclass of `Anthropic\Laravel\Resources\Messages` that declares either with another signature no longer loads.

### Connections Gain skills(), userProfiles() And organization()

**Likelihood Of Impact: Low**

`Anthropic::skills()` returns `Anthropic\Laravel\Resources\Skills`, the client's Skills resource with `createFromDisk()` and `createVersionFromDisk()`, and `Anthropic::userProfiles()` the client's user profiles resource. A connection's `organization()` is the Admin API with that connection's key. A `Connection` subclass that declares one of the three with another signature no longer loads.

### The Manager Gains Drivers For Cloud Platforms

**Likelihood Of Impact: Low**

`foundry`, `aws`, `bedrock-mantle`, `bedrock`, `google-cloud` and `vertex` are drivers of the package now, built by `createFoundryDriver()`, `createAwsDriver()`, `createBedrockMantleDriver()`, `createBedrockDriver()`, `createGoogleCloudDriver()` and `createVertexDriver()`. An `AnthropicManager` subclass that declares one of them needs the signature `(array $config): ClientContract`, and its `$config` no longer holds the top level's credentials, workspace, URL, headers or fallback models. A driver you registered with `Anthropic::extend()` under one of these names still runs in place of the package's, with the whole top level.

### The Manager Gains mcpTools() And mcpServer()

**Likelihood Of Impact: Low**

`Anthropic::mcpTools()` and `Anthropic::mcpServer()` are methods of the package now, so an `Anthropic::macro()` of yours with either name is never called: rename it. An `AnthropicManager` subclass that declares either with another signature no longer loads.

## To 1.16.0

This release requires `mozex/anthropic-php` 1.16. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1160) as well.

### The Messages Resource Gains structured()

**Likelihood Of Impact: Low**

`Anthropic::messages()` gains `structured()`, which sends a request with a structured output format and returns the parsed reply. A subclass of `Anthropic\Laravel\Resources\Messages` that declares `structured()` with another signature no longer loads.

### The Manager Gains tool()

**Likelihood Of Impact: Low**

`Anthropic::tool()` builds a tool definition from a class, an object or a closure. A subclass of `Anthropic\Laravel\AnthropicManager` that declares `tool()` with another signature no longer loads, and an `Anthropic::macro('tool', ...)` is now shadowed by the method.

## To 1.15.0

This release requires `mozex/anthropic-php` 1.15. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1150) as well.

### Streams Fall Back Too

**Likelihood Of Impact: Low**

With `ANTHROPIC_FALLBACK_MODELS` set, a refused stream now goes on with the next model's events, behind a `fallback` block, where it used to come back refused. The middleware also takes every `fallback` block out of the history you send back, one in the middle of a turn included.

### Anthropic::messages() Returns The Package's Own Resource

**Likelihood Of Impact: Low**

`Anthropic::messages()` and a connection's `messages()` return `Anthropic\Laravel\Resources\Messages`, which implements `MessagesContract` and passes every call to the client's resource, as `models()` already did. Its `createStreamed()` returns `Anthropic\Laravel\Responses\StreamResponse`, a subclass of the client's stream with `toEventStream()`, `toTextStream()` and `toVercelStream()`. Code typed against `MessagesContract` or the client's `StreamResponse` keeps working. A check like `instanceof Anthropic\Resources\Messages`, or `instanceof MessagesTestResource` under the fake, is now false, and a parameter or property typed with either class throws a `TypeError`: type it `MessagesContract`, and assert on the fake with `Anthropic::assertSent()`. Under the fake, `createStreamed()` hands your queued stream on as a copy with its callbacks, so after the code under test reads it, the queued instance's own `completed()` and `usage()` stay empty.

## To 1.14.0

This release requires `mozex/anthropic-php` 1.14. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1140) as well.

### Streams Add Their Tokens To Context

**Likelihood Of Impact: Low**

With `ANTHROPIC_CONTEXT=true`, a stream now adds its `anthropic_input_tokens` and `anthropic_output_tokens` to Context once it ends, as a non-streamed answer always did, so the counts include streamed calls. The config has a new `ledger` array, which `anthropic:install` names for a config published by an older release.

## To 1.13.0

This release requires `mozex/anthropic-php` 1.13. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1130) as well.

### An Empty Anthropic::fake() Answers Every Call

**Likelihood Of Impact: Low**

`Anthropic::fake()` with no responses used to throw on the first call. It now answers each call with its method's default fake until you queue a response. A test that relied on the throw adds `->preventStrayRequests()`. See the client's upgrade notes for the rest of the fake's changes, among them stream and batch-result fakes whose `meta()` now carries the other fakes' headers.

### Connections Are Anthropic\Laravel\Connection

**Likelihood Of Impact: Low**

`Anthropic::connection()` and `Anthropic::withApiKey()` return `Anthropic\Laravel\Connection`, a `ClientContract` that hands every call to the PHP client and adds `batch()`, where 1.12 returned the PHP client itself. Code that type-hints `ClientContract` keeps working. Code that checks for `Anthropic\Client` or `AnthropicFake`, or reads the client's properties, calls `->client()` first. `organization()`, `enterprise()` and `compliance()` still return the PHP client, and so do `app(ClientContract::class)` and `app('anthropic')`. `Anthropic::models()` returns `Anthropic\Laravel\Resources\Models`, a `ModelsContract` that adds `cached()` and hands every other call to the client's resource, so a check for `Anthropic\Resources\Models` changes. A subclass of `AnthropicManager` that overrides `connection()` or `withApiKey()` declares `Connection` as the return type, and one whose `resolve()` returns a client wraps it: `new Connection($client, $name)`.

## To 1.12.0

This release requires `mozex/anthropic-php` 1.12. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1120) as well.

### A Connection Manager Behind The Facade

**Likelihood Of Impact: Low**

`Anthropic::getFacadeRoot()` now returns `Anthropic\Laravel\AnthropicManager`, which forwards the calls it doesn't know to the default client, so `Anthropic::messages()` and the rest work as before. Code that read the root expecting the client should type-hint `Anthropic\Contracts\ClientContract` instead; `app('anthropic')` and `ClientContract` still give the client.

A new eager provider, `Anthropic\Laravel\AnthropicServiceProvider`, is auto-discovered. An app that lists its providers by hand (with `dont-discover`) adds it beside `Anthropic\Laravel\ServiceProvider`.

The config gains `connections` and `middleware`; `php artisan anthropic:install` names them when an older published file lacks them. An app with only laravel/ai's Anthropic key configured now gets a working client from it.

### Config Values Of The Wrong Type Throw

**Likelihood Of Impact: Low**

A config value of the wrong type throws `Anthropic\Exceptions\InvalidArgumentException` when the client is built, naming the key: an `api_version` or `base_url` that isn't a string (1.10.0 skipped it; `ANTHROPIC_BASE_URL=true` gives the boolean `true`), a `max_retries` that isn't a whole number of 0 or more, or a value in `headers` that isn't a string, number or boolean. A `beta` entry that isn't a string is still skipped, but a `beta` written by hand as one string, such as `env('ANTHROPIC_BETA')`, is now sent, split at its commas, where 1.10.0 ignored it.

### Nightwatch Records The Calls

**Likelihood Of Impact: Low**

With Laravel Nightwatch installed and enabled, its Guzzle middleware is now attached to the client, so the API calls show up in Nightwatch as outgoing requests. Set `ANTHROPIC_HTTP_NIGHTWATCH=false` to leave them out; a `config/anthropic.php` published earlier needs an `http` array with `'nightwatch' => (bool) env('ANTHROPIC_HTTP_NIGHTWATCH', true)` in it first (or the whole `http` block from the package's config).

### New Config Keys

**Likelihood Of Impact: Low**

The config has new keys: `auth_token` (`ANTHROPIC_AUTH_TOKEN`), `workspace_id` (`ANTHROPIC_WORKSPACE_ID`), `connect_timeout` (`ANTHROPIC_CONNECT_TIMEOUT`), `max_retries` (`ANTHROPIC_MAX_RETRIES`), `fallback_models` (`ANTHROPIC_FALLBACK_MODELS`), `context` (`ANTHROPIC_CONTEXT`), which adds each answer's request ID and token counts to Laravel's Context, `headers`, and `http`. The `http` array holds Guzzle middleware and four switches: `laravel_client` (`ANTHROPIC_HTTP_LARAVEL_CLIENT`), `laravel_events` (`ANTHROPIC_HTTP_LARAVEL_EVENTS`), `telescope` (`ANTHROPIC_HTTP_TELESCOPE`), which records each call in Telescope with tags, and `nightwatch` (`ANTHROPIC_HTTP_NIGHTWATCH`, on by default). A `config/anthropic.php` published earlier lacks them, and their variables do nothing until you copy the keys in; `php artisan anthropic:install` names the missing ones and adds the `.env` lines, commented out.

### Error Statuses Throw Subclasses Of ErrorException

**Likelihood Of Impact: Low**

`mozex/anthropic-php` 1.12 throws a subclass of `ErrorException` for each error status, such as `OverloadedException` for a 529, and the facade's calls do too. A `catch (ErrorException $e)` still catches them. Code comparing the exact class (`get_class($e) === ErrorException::class`) no longer matches, error trackers that group by class name file these under the new names, and a `rate_limit_error` in the middle of a stream is now a `RateLimitException` (status 200, no `Retry-After`).

### The Models lifecycle Filter Now Applies

**Likelihood Of Impact: Low**

A list in a query, such as `Anthropic::models()->list(['lifecycle' => ['retired']])`, used to go out in a form the API accepts and ignores, so the filter did nothing. It's now sent as `lifecycle[]=retired`, and the results follow it.

### Events For Every Request

**Likelihood Of Impact: Low**

Every HTTP attempt now dispatches `Anthropic\Laravel\Events\RequestSending`, `ResponseReceived`, and on a failure `RequestFailed` (with `RateLimited` on a 429). A listener for those classes, or a wildcard listener, now sees them. Nothing is built or dispatched while no listener waits.

## To 1.10.0

This release requires `mozex/anthropic-php` 1.10, whose changes reach you through the facade too: every error status throws `ErrorException`, `toArray()` returns every field the API sent, and a few response fields became nullable. Read its [upgrade notes](https://github.com/mozex/anthropic-php/blob/main/UPGRADING.md#to-1100) as well.

### Anthropic::fake() Also Replaces Injected Clients

**Likelihood Of Impact: Medium**

`Anthropic::fake()` used to swap only the facade, so a class that had the client injected through its constructor still got the real one and called the API during tests. The fake is now bound as `Anthropic\Contracts\ClientContract` too, so injected code gets it.

A dependency typed with the class, `Anthropic\Client`, can't take the fake: resolving it after `Anthropic::fake()` throws a `TypeError`. Type-hint the contract instead:

```php
use Anthropic\Contracts\ClientContract;

public function __construct(private ClientContract $client) {}
```

### New api_version And base_url Config Keys

**Likelihood Of Impact: Low**

The config has two new keys: `api_version` (`ANTHROPIC_API_VERSION`) and `base_url` (`ANTHROPIC_BASE_URL`). The package doesn't merge its defaults into a published config file, so a `config/anthropic.php` published by an earlier release lacks them, and setting the two variables does nothing until you add the keys:

```php
'api_version' => env('ANTHROPIC_API_VERSION'),
'base_url' => env('ANTHROPIC_BASE_URL'),
```

Running `php artisan anthropic:install` again names the keys your published file is missing. It also adds each `.env` line a file lacks, the two new ones commented out, since other tools read the same variable names: Prism reads `ANTHROPIC_API_VERSION`, and Claude Code and the official SDKs read `ANTHROPIC_BASE_URL`.

### Text Completions Is Deprecated

**Likelihood Of Impact: Low**

The API now rejects Text Completions requests on current models, and `mozex/anthropic-php` marks the resource deprecated. `Anthropic::completions()` keeps working for as long as the API serves your model. PHPStan's deprecation rules flag the `create()` and `createStreamed()` calls chained on it, but the facade's `completions()` itself can't carry the deprecation, so an IDE may not mark it; search for `Anthropic::completions(` and move those calls to the Messages API.

### Publishing The Config By Tag

**Likelihood Of Impact: None (Backwards Compatible)**

`php artisan vendor:publish --tag=anthropic-config` publishes the config file. The `--tag=config` command the docs used to show never published anything; publishing by provider keeps working.
