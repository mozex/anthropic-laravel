---
title: Resumable Messages
weight: 2
---

A long answer can stop in the middle of a sentence because it reached `max_tokens`. [Resumable Messages](https://platform.claude.com/docs/en/build-with-claude/resumption) (beta) give such a reply a token, and the next request carries the same turn on. Set a limit and the package does that for you:

```env
ANTHROPIC_MAX_RESUMES=3
ANTHROPIC_MAX_RETRIES=2
```

A Messages call that stops at `max_tokens`, at the API's own time limit or with `pause_turn` now goes on in up to three more requests, and you get one reply:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Broadcasting\PrivateChannel;

$message = Anthropic::messages()->createStreamed([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 32768,
    'messages' => [['role' => 'user', 'content' => $this->report->prompt()]],
])->broadcastTo(new PrivateChannel("reports.{$this->report->id}"));

$message->stop_reason; // 'end_turn'
```

It's off by default. The key is `max_resumes`, so a config file you published earlier needs that line first. It's read per connection: a `reports` connection with `'max_resumes' => 5` leaves the rest of the app as it is.

Turn retries on with it. A resuming request is retried on its own and never starts the turn over, but with `max_retries` at 0, one overloaded answer partway throws, and the reply you've already paid for is gone.

## Cost and budgets

Each resuming request is billed and sends the answer so far as input. The events fire for every request. The [usage ledger](./usage-ledger.md) gets a row per request for `create()`, and one row for a whole stream.

An enforced [token budget](./token-budgets.md) that runs out partway stops the resuming. You get the reply as it stands instead of a `BudgetExceeded`, so what was paid for isn't lost. A stream spends its budget when it ends, so one you open in `during()` and read outside the callback isn't held to it, resumes included.

## Replies that come back unfinished

A turn that reaches the limit, or gets no token, comes back unfinished. The cut block isn't in `content` then:

```php
if (in_array($response->stop_reason, ['max_tokens', 'server_timeout'], true)) {
    $partial = $response->incomplete_content[0]->text ?? '';

    $this->report->markIncomplete($partial);
}
```

The API gives tokens to long replies: one cut at 16,384 tokens can come back without any, so raise `max_tokens` before you count on this. Most requests with a strict tool or an output format get none either, so keep the check. For one call without it, pass `'resumption' => ['type' => 'disabled']`.

## Threads, conversations and tools

[Message threads](./threads.md#long-answers), [stored conversations](./conversations.md#answers-that-stop-early) and the [tool runner](./tool-use.md#the-tool-runner) finish their turns the same way. A thread and a stored conversation also keep the token of a turn that stopped at your limit, one from a tool run over them included, so you can go on later without sending anything again:

```php
$reply = $conversation->send($request->input('message'));

if ($reply->resumptionToken() !== null) {
    ContinueReply::dispatch($conversation); // calls $conversation->send()
}
```

`structured()` throws when a turn is still paused at the limit.

## Timeouts

`ANTHROPIC_REQUEST_TIMEOUT` applies to each request. Without a stream, a request for 32,000 tokens takes minutes, far past the default 30 seconds, so stream long answers from a queued job. The job's own `$timeout` has to cover the whole turn, and the queue's `retry_after` has to be longer than that. [`anthropic:doctor`](../reference/diagnostics.md) counts the resumes in the longest call it works out.

## With a refusal fallback

`max_resumes` and `fallback_models` can't be on one connection: the client throws when it's built, and `anthropic:doctor` says so. Give one of them a connection of its own:

```php
// config/anthropic.php
'max_resumes' => env('ANTHROPIC_MAX_RESUMES', 0),

'connections' => [
    'support' => [
        'max_resumes' => 0,
        'fallback_models' => ['claude-opus-4-8'],
    ],
],
```

---

For the check that decides on each resume, resuming by hand from a saved token, the stream events and the error codes, see the [Resumable Messages page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/resumption) or the [Anthropic guide](https://platform.claude.com/docs/en/build-with-claude/resumption).
