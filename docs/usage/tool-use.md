---
title: Tool Use
weight: 3
---

Tool use (function calling) lets you give Claude custom functions it can call during a conversation. Define the tools, Claude decides when to call them, your code executes them.

## Defining tools

```php
use Anthropic\Laravel\Facades\Anthropic;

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
                    'location' => [
                        'type' => 'string',
                        'description' => 'The city and state, e.g. San Francisco, CA',
                    ],
                ],
                'required' => ['location'],
            ],
        ],
    ],
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather in San Francisco?'],
    ],
]);
```

Write detailed descriptions. Claude uses them to decide when to call each tool.

## Tool classes

`php artisan make:anthropic-tool GetWeather` writes an invokable class in `app/Tools`. Its `__invoke()` parameters become the tool's input schema, and `#[Description]` on the class and on each parameter gives Claude its descriptions:

```php
namespace App\Tools;

use Anthropic\Schema\Attributes\Description;
use App\Services\WeatherService;

#[Description('Get the current weather in a given location')]
class GetWeather
{
    public function __construct(private WeatherService $weather) {}

    public function __invoke(#[Description('The city and state, e.g. San Francisco, CA')] string $location): string
    {
        return $this->weather->current($location);
    }
}
```

`Anthropic::tool()` resolves the class from the container, so the constructor gets its dependencies, and gives back an `Anthropic\Tools\Tool`. Its `toArray()` is the definition, named `get_weather` after the class, and `result()` runs it on a call and returns the `tool_result`:

```php
$weather = Anthropic::tool(GetWeather::class);

$response = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => [$weather->toArray()],
    'messages' => [['role' => 'user', 'content' => 'What is the weather in San Francisco?']],
]);

$results = collect($response->content)
    ->filter(fn ($block) => $weather->handles($block))
    ->map(fn ($block) => $weather->result($block))
    ->values()
    ->all();
```

`handles()` matches the tool's name and never a computer or browser toolset member of the same name. The input is checked against the schema before the tool runs, and an input that fails comes back to Claude as an `is_error` result listing what's wrong. Throw `Anthropic\Exceptions\ToolError` to answer with an error Claude can act on. Outside the tool runner, any other exception is thrown as it is, so it reaches your error tracker instead of the model. A closure works too, with its name: `Anthropic::tool(fn (string $location) => ..., name: 'get_weather')`. Pass `options: ['strict' => true]` for strict tool use, and `name:` when two tool classes share a short name (`Billing\LookUpOrder` and `Shipping\LookUpOrder` would both be `look_up_order`).

The definition is read from the class you name, and only the calls go to what the container resolves. So in a test, `$this->mock(GetWeather::class, fn ($mock) => $mock->shouldReceive('__invoke')->andReturn('15 degrees'))` keeps the tool's name and descriptions and answers from the mock. A name bound to an interface or an abstract class reads them from it, so put the `#[Description]`s there and keep its parameter names in the implementation.

An `input_schema` option takes a schema array, an `Illuminate\JsonSchema` type, an array of types or validation rules, as [structured output](./structured-output.md) does (not a class: a tool class's input comes from its `__invoke()`), and the tool then gets the input as an array. Rules give their schema only: a rule no schema can say, such as `exists`, isn't checked for a tool, and neither is a `decimal` field's `min`, `max`, `size` or `between` (the field is a string, and the schema gives the bound as a number), so validate inside it.

## The tool runner

`toolRunner()` runs the whole loop: it sends the request, runs the tools Claude calls, sends the results, and stops at a reply that calls none. The tools go in their own argument, never in the parameters. Tool classes go in by name and are resolved from the container; a closure goes in as `Anthropic::tool(fn (...) => ..., name: 'get_weather')`, and a server tool's plain definition is sent but never run:

```php
use Anthropic\Laravel\Facades\Anthropic;

$reply = Anthropic::messages()->toolRunner([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => $request->input('question')]],
], [GetWeather::class, LookUpOrder::class], maxIterations: 10)->runUntilDone();
```

Iterate it instead to see each reply as it comes. A tool that throws answers Claude with an `is_error` result and the exception's message, and the package reports the exception to your error tracker. That message reaches Claude too, so keep secrets out of it: a `QueryException` carries its SQL and bindings, so catch it in the tool and throw a `ToolError` that says what failed. Every call dispatches an `Anthropic\Laravel\Events\ToolCalled` event with the connection, the tool's name, input, result and whether it failed:

```php
use Anthropic\Laravel\Events\ToolCalled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

Event::listen(function (ToolCalled $event) {
    Log::info('Claude called a tool', ['tool' => $event->name, 'failed' => $event->isError]);
});
```

The event carries the whole result, a screenshot's image data included, which can be more than a queue takes (1 MB on SQS). The run stops when a listener throws or can't be queued, after the tool has run, so don't put `ShouldQueue` on one: dispatch a job from it with only the fields you need.

A tool that takes minutes can hand its work to a job and answer that it's running, so the run doesn't wait for it: see [Async Tools](./async-tools.md).

A long run belongs in a queued job, since each turn is an API call. A retried job starts the run over and calls its tools again, so make a tool that changes data safe to repeat. An API error on the runner's own requests still throws, so the job's retry and `ThrottlesAnthropic` see it, but one that a tool's own call to Claude gets is that tool's exception, and goes to Claude as its error.

The runner works over a [message thread](./threads.md), so each request after the first sends only its new messages; pass `thread: false` to send the whole history every time. Run over a thread of your own (`thread: $thread`) and a run Claude refuses is taken back whole, as `runTools()` on a [stored conversation](./conversations.md) does.

With [`max_resumes`](./resumption.md) set, a turn cut at `max_tokens` goes on by itself. When one stops at that limit all the same, the run ends there. To go on with it, run over a thread of your own (`thread: $thread`) or a stored conversation, which is paused then: another run over it without a message resumes the turn and answers all of its calls, those made before the pause included.

With `stream: true` each turn comes as the package's own stream, read inside the loop: once the loop body is done with a turn, the runner reads the rest and moves on. So a turn can't be handed to `toEventStream()` or the other browser responses, which read their stream after the controller returns. To stream a whole run to the browser, read every turn inside one response:

```php
return response()->eventStream(function () use ($request) {
    $runner = Anthropic::messages()->toolRunner([
        'model' => 'claude-sonnet-5-6',
        'max_tokens' => 1024,
        'messages' => [['role' => 'user', 'content' => $request->input('question')]],
    ], [GetWeather::class], stream: true);

    foreach ($runner as $stream) {
        yield from $stream->text();
    }
});
```

`runToolsEagerly: true` starts each tool call as soon as Claude moves on from it while the reply streams, so a reply with several calls runs the earlier ones before it ends. `->withTracing()` adds OpenTelemetry spans for the run and each tool call (it needs `open-telemetry/api`, as `OpenTelemetryMiddleware` does).

In tests, queue the replies on `Anthropic::fake()` (each as `CreateStreamedResponse::fake($reply)` for a streamed run) and check the tool results each turn sent:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\Blocks;

$fake = Anthropic::fake([
    CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_weather', ['location' => 'Paris'])]]),
    CreateResponse::fake(),
]);

// run the code that calls toolRunner()

// on the thread, the second request sends only the tool_result blocks, in one user message
$results = $fake->sent(Messages::class)[1]->args()[0]['messages'][0]['content'];
```

## The memory tool

`Anthropic\Laravel\Tools\DiskMemoryTool` runs the [memory tool](https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool) on a `Storage` disk, so Claude's notes can sit on S3 as easily as on the local disk. Give each user a directory of their own:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Tools\DiskMemoryTool;
use Illuminate\Support\Facades\Storage;

$memory = new DiskMemoryTool(Storage::disk('s3'), "memories/{$request->user()->id}");

$reply = Anthropic::messages()->toolRunner([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => $request->input('message')]],
], [$memory])->runUntilDone();
```

Take the ID from a user you know is there. With `$user?->id` and no user, the directory would be `memories/`, the one that holds everyone's, so the tool throws on a directory with an empty part (pass `.` to use a whole disk).

Every path Claude sends stays inside that directory: one that climbs out with `..` is refused with an error Claude reads, and `/memories` itself can't be deleted. A `view` shows up to 16,000 characters of a file and tells Claude where to read on. A disk can't create a file exclusively or move one safely, so `create` and `rename` check first, which two writers at once can race. In tests, `Storage::fake('memory')` gives the tool a disk you can read back.

## Computer and browser toolsets

Extend `Anthropic\Tools\Toolsets\ComputerToolset` or `BrowserToolset`, override the members your environment can run, and pass the class name: the container builds it, so a driver can take its dependencies in the constructor. A computer toolset serving `type`, `key` or `hold_key`, or a browser one with `javascript_exec` or `file_upload` turned on in `configs` (both are off by default), needs a `confirm` callback, which its own constructor passes on:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Tools\Toolsets\ComputerToolset;
use Anthropic\Tools\Toolsets\ToolsetCall;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class Desktop extends ComputerToolset
{
    public function __construct(private Display $display, User $user)
    {
        // a queued job has no signed-in user, so the Gate asks about the one passed in
        parent::__construct(confirm: fn (ToolsetCall $call): bool => ! in_array($call->member, ['type', 'key', 'hold_key'], true)
            || Gate::forUser($user)->allows('type-on-desktop'));
    }

    // screenshot(), leftClick(), type() ...
}

// built with the user the job runs for; a class name alone would get an empty User from the container
Anthropic::messages()->toolRunner($parameters, [app()->make(Desktop::class, ['user' => $this->user])])->runUntilDone();
```

Every call fires `ToolCalled` with the toolset's name, a refused or skipped one too. A member's exception answers Claude with `Error: <message>` but isn't reported, since the toolset catches it: report it in the driver, or watch `ToolCalled`'s `isError`. A setup or contract mistake (a `confirm` a toolset needs and lacks, a `browserState()` that throws, an `execute()` override returning the wrong type) stops the run with a `ToolsetException`; in a queued job that fails the job, and its retry runs the tools again. The [PHP docs' toolsets section](https://mozex.dev/docs/anthropic-php/v1/usage/tool-use#running-computer-and-browser-toolsets) has the hooks, the URL and file policies and the browser's `browser_state`.

## MCP tools

With [laravel/mcp](https://laravel.com/docs/13.x/mcp) installed, `Anthropic::mcpTools()` turns an MCP client's tools into runner tools. Pass a client, or the name it's registered or configured under (the `clients` in `config/mcp.php`):

```php
use Anthropic\Laravel\Facades\Anthropic;

$reply = Anthropic::messages()->toolRunner($parameters, [
    ...Anthropic::mcpTools('github'),
    LookupOrder::class,
])->runUntilDone();
```

Each call goes through the client, so its token or OAuth session and its timeout apply, and it fires `ToolCalled` like any tool. A client failure reaches Claude as `Error: The [x] MCP tool's server failed the call.`, without the server's URL, and the original goes to your error tracker; an error the server answers with goes with its own text. Listing the tools connects to the server, so build them where the run starts, not in a constructor that runs on every request. A tool the API can't take (`issues.list`, with its dot, or one without an object schema) is left out with a warning in the log; leave it out yourself with the client's `exceptTools()` or its `tools.except` config key. The second argument goes on every tool, so leave `cache_control` out of it: a request takes four breakpoints.

The API refuses two tools of one name. When two servers share one, give a server's tools a prefix, which Claude sees and the server doesn't: `Anthropic::mcpTools('gitlab', prefix: 'gitlab_')`.

`Anthropic::fake()` doesn't reach the MCP client, which still talks to its server. In tests, register a client of your own with `Laravel\Mcp\Facades\Mcp::registerClient()`, or, for a server reached by URL, fake its HTTP with `Http::fake()`. The [PHP docs' MCP section](https://mozex.dev/docs/anthropic-php/v1/usage/tool-use#tools-from-an-mcp-server) covers how results convert, and how prompts and resources become messages and content blocks.

## Reading tool calls

When Claude decides to use a tool, the response contains `tool_use` content blocks:

```php
$response->content[1]->type;              // 'tool_use'
$response->content[1]->id;                // 'toolu_01RnYGkgJusAzXvcySfZ2Dq7'
$response->content[1]->name;              // 'get_weather'
$response->content[1]->input['location']; // 'San Francisco, CA'

$response->stop_reason; // 'tool_use'
```

## Sending tool results back

Execute the tool in your Laravel code, then send the result back in a second request:

```php
// First request
$response = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => $tools,
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather in San Francisco?'],
    ],
]);

// Execute the tool (your code)
$toolUse = collect($response->content)->firstWhere('type', 'tool_use');
$weather = app(WeatherService::class)->get($toolUse->input['location']);

// Second request with the result
$followUp = Anthropic::messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => $tools,
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather in San Francisco?'],
        ['role' => 'assistant', 'content' => $response->toArray()['content']],
        [
            'role' => 'user',
            'content' => [
                [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUse->id,
                    'content' => json_encode($weather),
                ],
            ],
        ],
    ],
]);

echo collect($followUp->content)->firstWhere('type', 'text')?->text;
// "The current weather in San Francisco is 65°F with partly cloudy skies."
```

The `tool_use_id` in the result must match the `id` from Claude's tool call.

## Dispatching tool calls to services

A clean pattern is to map tool names to Laravel service classes:

```php
$toolRegistry = [
    'get_weather' => WeatherService::class,
    'search_products' => ProductSearchService::class,
    'send_email' => EmailService::class,
];

$toolsets = [
    'computer' => ComputerActions::class,
    'browser' => BrowserActions::class,
];

foreach ($response->content as $block) {
    if ($block->type !== 'tool_use') {
        continue;
    }

    if ($block->toolset_name !== null) {
        // A computer or browser toolset member: dispatch on the pair, echo the toolset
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

Each service handles one tool. The dispatcher finds the right class via the container, which means you get full dependency injection, interfaces, and testability.

The `toolset_name` check matters once you give Claude the computer or browser toolset (`['type' => 'computer_toolset_20260801']`). Their member tools (`screenshot`, `left_click`, `navigate` ...) arrive as ordinary `tool_use` blocks, and a custom tool of yours can share a member's name. Dispatch on `toolset_name` and `name` together, never on `name` alone. Send `toolset_name` back on every member's result and only on those: the API rejects a member result without it.

Calls Claude makes from its code execution sandbox ([programmatic tool calling](https://mozex.dev/docs/anthropic-php/v1/usage/server-tools#calling-your-tools-from-code-execution)) come through the same loop with `caller->type` set to `'code_execution_20260120'`. Run them like any other call: the sandbox waits for your answer, about four minutes at most. The reply to them holds only `tool_result` blocks, no text, and the request passes the paused response's `container` ID.

## Error results

If a tool fails, tell Claude with `is_error`:

```php
[
    'type' => 'tool_result',
    'tool_use_id' => $toolCallId,
    'is_error' => true,
    'content' => 'Location not found. Please check the city name.',
]
```

Claude will typically apologize and retry or ask for clarification. A tool class does this when it throws a `ToolError`.

## Controlling tool use

The `tool_choice` parameter influences when Claude uses tools:

```php
// Force a specific tool
'tool_choice' => ['type' => 'tool', 'name' => 'get_weather']

// Force at least one tool
'tool_choice' => ['type' => 'any']

// Let Claude decide (default)
'tool_choice' => ['type' => 'auto']

// Prevent tool use
'tool_choice' => ['type' => 'none']
```

Every Fable, Mythos, Opus and Sonnet model from Claude 5.1 on returns a 400 for `any` and `tool`, and so does budget-based [thinking](./thinking.md) on any model; use `auto` with `'strict' => true` there.

---

For the full tool use workflow, multiple tool calls, the computer and browser toolsets, strict schema validation, and the complete `tool_choice` reference, see the [Tool Use page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/tool-use) or the [Tool use guide](https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview) on the Anthropic docs.
