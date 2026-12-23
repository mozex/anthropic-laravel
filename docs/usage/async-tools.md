---
title: Async Tools
weight: 3
---

A tool that takes minutes doesn't fit in a request, and with an ordinary tool Claude can't say anything until it's done. With [async tools](https://platform.claude.com/docs/en/agents-and-tools/tool-use/async-tools), your tool dispatches a queued job and answers that the work has started. Claude goes on, and the job sends the outcome when it's there.

It works on [stored conversations](./conversations.md), and needs one more table. If you published the conversations' migration in an earlier version, publish the new one alone:

```bash
php artisan vendor:publish --tag=anthropic-conversation-results-migration
php artisan migrate
```

A new install gets both with `--tag=anthropic-conversation-migrations`.

## A tool backed by a job

Dispatch the job from the tool and return a `ToolRunning`. The `ToolCall` parameter holds the call's ID, which the job needs. It isn't part of the tool's schema, so Claude doesn't see it:

```php
namespace App\Claude\Tools;

use Anthropic\Laravel\Conversations\Conversation;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use App\Jobs\BuildExport;
use App\Models\Export;

#[Description('Export the orders of one month as a CSV. It takes a few minutes.')]
class ExportOrders
{
    public function __construct(private Conversation $conversation) {}

    public function __invoke(string $month, ToolCall $call): ToolRunning
    {
        $export = Export::create([
            'conversation_id' => $this->conversation->id,
            'tool_use_id' => $call->id,
            'month' => $month,
        ]);

        BuildExport::dispatch($export);

        return new ToolRunning("Started export {$export->id}. It is still running.");
    }
}
```

Name the job in that text and say that it's still running. Nothing in it should read like an outcome.

Put the wait tool beside your own on every run. Claude calls it when it has nothing to do until a result comes:

```php
use Anthropic\Tools\WaitTool;

$conversation->runTools([new ExportOrders($conversation), WaitTool::class], $request->input('message'));
```

This tool is passed as an object because it needs its conversation. One that doesn't can go in by class name.

The first run stores the tools' definitions with the conversation. If yours begins with a plain `send()`, give it the tools as it starts, since a [threaded](./conversations.md) one can't get others later. Class names don't work there, so pass objects:

```php
use Anthropic\Laravel\Facades\Anthropic;

$conversation = $user->startClaudeConversation([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 4096,
    'tools' => [Anthropic::tool(ExportOrders::class), new WaitTool],
]);
```

The run ends while the export goes on, so no worker waits for it. `$conversation->runningCalls()` lists what's still going, for a "working on it" line in your UI.

## Sending the outcome

When the work is done, the job calls `finish()` on the conversation and leaves the next turn to a second, small job:

```php
use Anthropic\Exceptions\ToolError;

class BuildExport implements ShouldQueue
{
    use Queueable;

    public function __construct(public Export $export) {}

    public function handle(): void
    {
        $url = $this->export->build();

        $this->export->conversation->finish($this->export->tool_use_id, "Export {$this->export->id} is ready: {$url}");

        ContinueConversation::dispatch($this->export->conversation);
    }

    public function failed(): void
    {
        $this->export->conversation->finish($this->export->tool_use_id, new ToolError("Export {$this->export->id} failed."));

        ContinueConversation::dispatch($this->export->conversation);
    }
}
```

```php
class ContinueConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $backoff = 15;

    public function __construct(public Conversation $conversation) {}

    public function handle(): void
    {
        $reply = $this->conversation->continueRun([new ExportOrders($this->conversation), WaitTool::class]);

        if ($reply !== null) {
            ConversationReplied::dispatch($this->conversation);
        }
    }
}
```

Keep the two apart. `finish()` only inserts a row and waits for nothing. `continueRun()` waits for the conversation's lock like any turn, and throws a `LockTimeoutException` when another turn holds it for longer than `wait_seconds`. That job can be tried again without exporting anything twice. The `failed()` method matters as much: without it, a job that dies leaves Claude waiting for good.

`finish()` takes what a tool can return, and `progress()` tells Claude how far the work is. An update goes with the next request there is another reason for, since each one costs a request.

`continueRun()` returns `null` and sends nothing when there's nothing to go on with:

- Another turn took the outcome. A run that's under way looks for new results after each reply, and so does the user's next message as it starts.
- The conversation is paused at a [token limit](./conversations.md#answers-that-stop-early), or an earlier `send()` left a tool call unanswered.
- It was called inside a run of the same conversation, which is what happens on the `sync` queue. That run picks the outcome up itself.

So only one of two jobs that finish together gets the reply, and your event fires once.

## While it runs

The user can keep writing. `$conversation->send('How far is it?')` answers Claude's wait and sends the message, and an outcome that's there goes with it. Claude Haiku 5.5 misses a result more often when a message comes with it, so call `continueRun()` first on that model.

If the user cancels, stop your job and end the call: `$conversation->finish($id, new ToolError('Export 12: This tool call was stopped before it finished. Its outcome is unknown.'))`.

A fork made while a call runs has that call too, but your job only knows the first conversation. Call `finish()` on the fork as well.

Claude may call another tool before the one it's waiting for is done. A tool that pays, deletes or deploys has to look up its approval in your own tables, not rely on what Claude read in a result.

## In tests

On the `sync` queue the whole exchange happens inside `runTools()`, so a feature test needs only the replies:

```php
Anthropic::fake([
    CreateResponse::fake(['id' => 'msg_1', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('export_orders', ['month' => '2026-11'], 'toolu_1')]]),
    CreateResponse::fake(['id' => 'msg_2', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('wait', [], 'toolu_2')]]),
    CreateResponse::fake(['id' => 'msg_3', 'content' => [Blocks::text('Your export is ready.')]]),
]);

$conversation->runTools([new ExportOrders($conversation), WaitTool::class], 'Export November.');

Anthropic::assertSentTimes(Messages::class, 3);
```

Batches don't take async tools, and `compactBeforeNextTurn()` can't be used once a call has run on.

---

For message threads without a database, holding a run in a worker of your own, and the limits, see the [Async Tools page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/async-tools) or the [Anthropic guide](https://platform.claude.com/docs/en/agents-and-tools/tool-use/make-tool-calls-async).
