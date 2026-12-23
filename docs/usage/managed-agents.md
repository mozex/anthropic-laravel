---
title: Managed Agents
weight: 10
---

With [Claude Managed Agents](https://platform.claude.com/docs/en/managed-agents/overview) Anthropic runs the agent loop and gives Claude a sandbox to work in, so a task that takes an hour doesn't hold one of your queue workers. An **agent** is the model, the prompt and the tools; an **environment** says how the sandbox is set up; a **session** is one agent at work on one task. It's in beta, and `Anthropic::agents()`, `Anthropic::environments()` and `Anthropic::sessions()` send the beta header themselves.

## Creating the agent once

Agents and environments are set up once and reused, so create them in a command and keep their IDs in config:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Console\Command;

class SetUpReportAgent extends Command
{
    protected $signature = 'reports:agent';

    public function handle(): void
    {
        $environment = Anthropic::environments()->create([
            'name' => 'reports-'.app()->environment(),
            'config' => [
                'type' => 'cloud',
                'networking' => ['type' => 'limited', 'allow_package_managers' => true],
                'packages' => ['pip' => ['pandas']],
            ],
        ]);

        $agent = Anthropic::agents()->create([
            'name' => 'Report writer',
            'model' => 'claude-opus-5-6',
            'system' => 'Write the report as /mnt/session/outputs/report.md.',
            'tools' => [['type' => 'agent_toolset_20260401']],
        ]);

        $this->line("REPORT_ENVIRONMENT_ID={$environment->id}");
        $this->line("REPORT_AGENT_ID={$agent->id}");
    }
}
```

`limited` networking keeps the sandbox, and the agent's web tools, to the hosts in `allowed_hosts`. `packages` needs `allow_package_managers`, which also opens the public registries and code hosts, such as PyPI, npm and GitHub. Something the agent reads could trick it into sending your data to any host it can reach, so when that input isn't yours, leave both out and list only the hosts the task needs.

To change the agent later, update it. That makes a new version, which new sessions use:

```php
$agent = Anthropic::agents()->retrieve(config('services.reports.agent'));

Anthropic::agents()->update($agent->id, [
    'system' => $newPrompt,
    'version' => $agent->version, // a 409 if someone changed it since
]);
```

`tools`, `mcp_servers` and `skills` are replaced whole, so change the list you read and send it all back, each custom tool's `permission_policy` included.

## Starting a session

Store the session's ID on the model it works for:

```php
$session = Anthropic::sessions()->create([
    'agent' => config('services.reports.agent'),
    'environment_id' => config('services.reports.environment'),
    'title' => "Report {$report->id}",
    'metadata' => ['report_id' => (string) $report->id],
    'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '200', 'currency' => 'USD']], // $2.00
    'resources' => [
        ['type' => 'file', 'file_id' => $report->file_id, 'mount_path' => '/sales.csv'],
    ],
    'initial_events' => [[
        'type' => 'user.message',
        'content' => [['type' => 'text', 'text' => 'Write the quarterly report from /mnt/session/uploads/sales.csv.']],
    ]],
]);

$report->update(['claude_session_id' => $session->id]);
```

`create()` returns as soon as the session exists, so this can run in a controller. A retried job would start a second session and pay for both, so check the column first there. A budget can only be added here. `update()` can raise or remove it later, and that's how a session that stopped at it goes on.

## Showing a reply as it's written

To ask a session something while someone watches, follow it from a queued job. `follow()` sends the message once, gives you each event as it happens, and reconnects by itself when the connection drops:

```php
use Anthropic\Laravel\Facades\Anthropic;
use App\Models\Report;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Broadcast;

class AskAboutReport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1; // a second try would send the question again

    public function __construct(public Report $report, public string $question) {}

    public function handle(): void
    {
        $events = Anthropic::sessions()->events()->follow(
            $this->report->claude_session_id,
            ['event_deltas' => ['agent.message']],
            send: [['type' => 'user.message', 'content' => [['type' => 'text', 'text' => $this->question]]]],
        );
        $questionId = $stopReason = null;
        $taken = false;
        $live = true;

        foreach ($events as $event) {
            // the question comes first, and again once the agent takes it: what's in between answers something else
            $questionId ??= $event->id;
            $taken = $taken || ($event->id === $questionId && $event->processedAt !== null);

            if (! $taken) {
                continue;
            }

            if ($event->type === 'event_delta' && $live) {
                // after one that can't be sent, the rest are skipped
                $live = $this->tell('reply.delta', ['id' => $event->eventId, 'text' => $event->text()]);
            }

            if ($event->type === 'agent.message') {
                $this->report->messages()->firstOrCreate(['event_id' => $event->id], ['text' => $event->text()]);
                $this->tell('reply.saved', ['id' => $event->id]);
            }

            if ($event->type === 'session.status_idle') {
                $stopReason = $event->stopReason;

                break;
            }
        }

        $this->tell('reply.done', ['stop_reason' => $stopReason]); // null when the session itself ended
    }

    public function failed(): void
    {
        $this->tell('reply.failed', []);
    }

    private function tell(string $name, array $data): bool
    {
        // an update that can't be sent is reported, and doesn't cost the reply
        return rescue(function () use ($name, $data): bool {
            Broadcast::private("reports.{$this->report->id}")->as($name)->with($data)->sendNow();

            return true;
        }, false);
    }
}
```

The browser appends each `reply.delta` to the message with that `id`. Under load the API can stop sending them partway, so on `reply.saved` have it fetch the stored message and show that. A turn that fails or is refused can end without its message: at `reply.done` or `reply.failed`, drop whatever got no `reply.saved`.

A session at its budget refuses the message, and so does one that waits for an answer to a tool call (unless it has async tools). The job then fails with a `BadRequestException`.

The job holds a worker until the agent stops, so keep it for replies someone waits for, on a queue whose `retry_after` is longer than the job's `$timeout`. For the hour-long report, let the webhook below tell you.

This agent has no tools of your own. If yours does, make a runner before the loop, with `$runner = Anthropic::sessions()->events()->toolRunner($sessionId, [FindOrder::class])`, and call `retry(5, fn () => $runner->runWaiting($event), 2000)` for each event: it throws when the API can't be reached, and a session that waits for a result sends no event to try again on. Don't leave at an idle whose `stopReason` is `requires_action`: one can come even for a call you've just answered. When nobody watches the reply, the job below needs no worker of its own.

## Running your own tools

A custom tool's calls come to your app, and the agent waits for each result. Write the tool as an invokable class (`php artisan make:anthropic-tool FindOrder` makes one), and give the agent its definition:

```php
$agent = Anthropic::agents()->create([
    'name' => 'Support',
    'model' => 'claude-opus-5-6',
    'tools' => [
        Anthropic::tool(FindOrder::class)->toAgentTool(),
        Anthropic::tool(RefundOrder::class)->toAgentTool('always_ask'), // a person decides on each call
    ],
]);
```

Then dispatch `RunSessionTools` right after each message you send:

```php
use Anthropic\Laravel\Sessions\RunSessionTools;

Anthropic::sessions()->events()->send($ticket->claude_session_id, ['events' => [
    ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => $question]]],
]]);

RunSessionTools::dispatch($ticket->claude_session_id, [FindOrder::class, RefundOrder::class]);
```

The job runs the calls that wait, sends their results, and queues itself again to look a few seconds later, so no worker sits idle while the agent thinks. It stops when the agent's turn ends, or after an hour. Each call fires a [`ToolCalled`](./tool-use.md) event with the session's ID, and a tool's exception is reported while the agent gets its message as an error.

It has to run on a queue with a worker and with delays, so not on an SQS FIFO queue. On the `sync` driver it runs the whole session inside the request. It can't have a chain or be in a batch, since each look is a job of its own: do what comes next in a [`SessionToolsEnded`](#when-its-done) listener.

### Tools that know whose session it is

A tool that takes a customer's ID from Claude trusts whatever Claude writes. Extend the job, and hand the tools the customer from your own records:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Sessions\RunSessionTools;
use Anthropic\Responses\Sessions\SessionEvent;
use App\Models\Ticket;
use App\Tools\FindOrder;
use App\Tools\RefundOrder;

class RunTicketTools extends RunSessionTools
{
    public ?int $timeout = 120;

    public function __construct(public Ticket $ticket)
    {
        parent::__construct($ticket->claude_session_id);
    }

    public function tools(): array
    {
        return [new FindOrder($this->ticket->customer), new RefundOrder($this->ticket->customer)];
    }

    public function confirm(SessionEvent $call): bool|string|null
    {
        // true, false, a reason to deny, or null while nobody has decided; cast `approved` to a boolean,
        // or the database's 1 is read as a reason to deny
        return $this->ticket->approvals()->firstWhere('call_id', $call->id)?->approved;
    }
}

RunTicketTools::dispatch($ticket);
```

`$timeout` has to leave room for your slowest tool twice over, since the job starts no new call after half of it, and the queue's `retry_after` goes above it. `$every` is the seconds between two looks (5, growing to 30 while nothing happens) and `$until` when it gives up (3600). For a tenant's own key, override `client()` and return `Anthropic::withApiKey($key)`: the key is read in the worker and never lands in the queue.

### Asking a person

When nobody has decided on a call, the job dispatches `SessionCallWaiting`, once for each call, and ends if there's nothing else to do. Store the question there and tell someone:

```php
use Anthropic\Laravel\Events\SessionCallWaiting;

Event::listen(function (SessionCallWaiting $event) {
    if ($event->needsConfirmation) {
        Ticket::firstWhere('claude_session_id', $event->sessionId)
            ?->approvals()->create(['call_id' => $event->call['id'], 'input' => $event->call['input']]); // cast `input` to an array
    }
});
```

`needsConfirmation` is false for a call that only lacks its tool, usually because a name doesn't match. A call that was allowed and turns out to lack its tool is dispatched a second time, that way. When a listener throws, the job tries the event again, three times at most. Once the person has decided, save it and dispatch the job again. `confirm()` then sends the decision, and the tool runs only if it was a yes.

### When it's done

`SessionToolsEnded` says that nobody looks after the session's calls any more, until you dispatch the job again:

| `endedBy` | What happened |
|-----------|---------------|
| `idle` | The agent's turn ended. `stopReason` is `end_turn`, `budget_reached`, `retries_exhausted` or `refusal` |
| `requires_action` | The calls in `waiting` wait for someone else |
| `terminated` | The session failed, or was archived or deleted |
| `timeout` | `$until` passed. If the agent is still at work, dispatch the job again |
| `failed` | The job failed: the API refused a request, or your code threw three times |

Dispatch the job after everything you send the session, even when one may still be running. The newest one takes the session over with its own tools, and the one before it stops at its next look without an event.

### Each call runs once

Which calls ran is kept in the cache for 30 days, so an overlapping job or a restarted worker doesn't run one twice. That only holds if every worker shares the store and nothing empties it. `php artisan optimize:clear`, which many deploy scripts run, clears the default store, and a refund that was under way would then run again. Name another store in your `.env`:

```
ANTHROPIC_SESSION_TOOLS_STORE=redis-persistent
```

If a worker dies in the middle of a tool, the agent is told, once the job's `$timeout` has passed (15 minutes without one), that the call's outcome is unknown.

For work that takes longer than a job should, return a `ToolRunning` from the tool, as with [async tools](./async-tools.md), and give the result where the work ends. The tool gets the call's ID and the session's through a `ToolCall` parameter:

```php
Anthropic::sessions()->events()->finish($this->sessionId, $this->callId, "The export is at {$url}.");

RunTicketTools::dispatch($this->ticket);
```

Call `finish()` in the job's `failed()` method too, with a `ToolError`. The agent waits until it has a result.

## Picking up the result

The session's `status` goes from `running` to `idle` when the agent stops, or to `terminated` when it hits an error it can't recover from. Rather than polling for it, let a [webhook](./webhooks.md) tell you. Subscribe the endpoint to `session.status_idled` and `session.status_terminated` in the Console, and queue the listener:

```php
use Anthropic\Laravel\Events\WebhookReceived;
use Anthropic\Laravel\Facades\Anthropic;
use App\Models\Report;
use Illuminate\Contracts\Queue\ShouldQueue;

class StoreReport implements ShouldQueue
{
    // an output file can appear a few seconds after the session goes idle
    public int $delay = 15;

    public function handle(WebhookReceived $received): void
    {
        $data = $received->event->data;

        if (! in_array($data->type, ['session.status_idled', 'session.status_terminated'], true)) {
            return;
        }

        // the endpoint can serve sessions this model knows nothing about
        $report = Report::firstWhere('claude_session_id', (string) $data->id);

        if ($report === null) {
            return;
        }

        if ($data->type === 'session.status_terminated') {
            // it failed, or you archived it
            $report->update(['failed_at' => now()]);

            return;
        }

        $files = Anthropic::files()->iterate([
            'scope_id' => $report->claude_session_id,
            'betas' => ['managed-agents-2026-04-01'],
        ]);

        foreach ($files as $file) {
            if ($file->downloadable) {
                Anthropic::files()->downloadToDisk($file->id, 's3', "reports/{$report->id}/".basename($file->filename));
            }
        }

        $session = Anthropic::sessions()->retrieve($report->claude_session_id);
        $report->update(['cost_in_cents' => $session->usage?->listCost?->amount]);
    }
}
```

`idle` means the agent waits, not that it succeeded: it also goes idle at its budget, or when it needs an answer from you. A file you mounted is on that list too, but can't be downloaded.

Webhooks come from the Claude API and [Claude Platform on AWS](../reference/platforms.md). On Google Cloud, check the sessions of unfinished reports from a scheduled command instead, with `Anthropic::sessions()->retrieve($id)->status`.

## Cleaning up

A session keeps its history until you delete it, along with the files it wrote:

```php
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Laravel\Facades\Anthropic;

static::deleting(function (Report $report): void {
    if ($report->claude_session_id === null) {
        return;
    }

    try {
        Anthropic::sessions()->delete($report->claude_session_id);
    } catch (NotFoundException) {
        // already gone
    }
});
```

A `running` session can't be deleted: the API's error leaves the hook, so the report stays too. Stop the agent first with `Anthropic::sessions()->events()->send($id, ['events' => [['type' => 'user.interrupt']]])`, and delete the report once the session's `status` is `idle`, a moment later. On a model with `SoftDeletes`, use `forceDeleting`, or a report you restore has lost its session. `archive()` keeps the history and takes no more messages.

## Testing

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Sessions;
use Anthropic\Responses\Sessions\SessionResponse;

Anthropic::fake([SessionResponse::fake(['id' => 'sesn_1', 'status' => 'running'])]);

$this->post("/reports/{$report->id}/write")->assertOk();

expect($report->refresh()->claude_session_id)->toBe('sesn_1');

Anthropic::assertSent(Sessions::class, fn (string $method, array $parameters) => $method === 'create'
    && $parameters['metadata'] === ['report_id' => (string) $report->id]);
```

A job that follows a session gets its events from `SessionEventStream::fake()`:

```php
use Anthropic\Resources\SessionEvents;
use Anthropic\Responses\Sessions\SessionEventStream;

Anthropic::fake()->respondTo([SessionEvents::class, 'stream'], fn () => SessionEventStream::fake([
    ['type' => 'agent.message', 'id' => 'sevt_1', 'processed_at' => '2026-03-15T10:00:00Z', 'content' => [['type' => 'text', 'text' => 'Sales grew by 4%.']]],
    ['type' => 'session.status_idle', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:01Z', 'stop_reason' => ['type' => 'end_turn']],
]));

AskAboutReport::dispatchSync($report, 'How were sales?');

expect($report->messages()->sole()->text)->toBe('Sales grew by 4%.');

Anthropic::assertSent(SessionEvents::class, fn (string $method) => $method === 'send');
```

For a job that runs tools, give the fake a history that holds a call. On the `sync` queue the job runs to its end at once, and nothing sleeps:

```php
use Anthropic\Laravel\Sessions\RunSessionTools;
use Anthropic\Resources\SessionEvents;
use Anthropic\Responses\Sessions\SessionEventListResponse;

Anthropic::fake()->respondTo([SessionEvents::class, 'list'], SessionEventListResponse::fake(['data' => [
    ['type' => 'agent.custom_tool_use', 'id' => 'sevt_1', 'processed_at' => '2026-03-15T10:00:00Z', 'name' => 'find_order', 'input' => ['number' => '1234'], 'evaluated_permission' => 'allow'],
    ['type' => 'session.status_idle', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:01Z', 'stop_reason' => ['type' => 'requires_action', 'event_ids' => ['sevt_1']]],
]]));

RunSessionTools::dispatchSync('sesn_1', [FindOrder::class]);

Anthropic::assertSent(SessionEvents::class, fn (string $method, string $sessionId, array $parameters) => $method === 'send'
    && $parameters['events'][0]['custom_tool_use_id'] === 'sevt_1');
```

To check that your code dispatches it, use `Queue::fake()` and `Queue::assertPushed(RunSessionTools::class, fn ($job) => $job->sessionId === 'sesn_1')`.

---

For permission policies, the runner's own options, previews, a session's history, overriding an agent for one session, repositories, memory stores and every field, see the [Managed Agents page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/managed-agents) or the [Managed Agents guides](https://platform.claude.com/docs/en/managed-agents/overview) on the Anthropic docs.
