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

This agent has no tools of your own. If yours does, answer its calls inside the loop, and don't leave at an idle whose `stopReason` is `requires_action`: one can come even for a call you've just answered.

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

---

For custom tools and their permission policies, answering tool calls, previews, a session's history, overriding an agent for one session, repositories, memory stores and every field, see the [Managed Agents page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/managed-agents) or the [Managed Agents guides](https://platform.claude.com/docs/en/managed-agents/overview) on the Anthropic docs.
