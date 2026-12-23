---
title: Message Threads
weight: 2
---

A message thread keeps the conversation on the API's side, so each turn sends only its new messages. The thread adds the `message-threads-2026-08-12` beta itself.

```php
use Anthropic\Laravel\Facades\Anthropic;

$thread = Anthropic::messages()->thread([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'system' => 'You help customers of '.config('app.name').'.',
]);

$thread->send(['role' => 'user', 'content' => 'My order hasn\'t arrived.']);
$reply = $thread->send(['role' => 'user', 'content' => 'It was order 1234.']);
```

The saving comes from several turns in one process, a queued job or a tool loop, say. Every turn goes through `Anthropic::messages()`, so it lands in the usage ledger, counts against token budgets and dispatches the request events like any other call. `sendStream()` gives the package's stream, with `toEventStream()` and the rest:

```php
return $thread->sendStream(['role' => 'user', 'content' => $request->input('message')])->toEventStream();
```

The turn is in progress until that stream ends or is dropped, and its reply is recorded then.

## Across requests

A thread lives as long as its PHP object. To carry a conversation from one request or job to the next, keep its state as JSON, and `restore()` it on a new thread:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Illuminate\Support\Facades\Cache;

Cache::put("support-chat:{$user->id}", json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION), now()->addHour());

$thread = Anthropic::messages()->thread(['model' => 'claude-sonnet-5-6', 'max_tokens' => 1024, 'tools' => $tools]);

if ($state = Cache::get("support-chat:{$user->id}")) {
    $thread->restore($state);
}
```

`restore()` puts the stored fields in place of the ones above. The state never holds an MCP server's `authorization_token`, so with MCP servers, call `$thread->update(['mcp_servers' => [...]])` after it. Tools come back as their definitions, which is all a thread sends; give a [tool run](./tool-use.md#the-tool-runner) its tools again.

The restored thread goes on from its last reply, so its next turn still sends only the new messages. The API keeps a thread for a few minutes after its last reply, an hour at most, and once it's gone, that turn sends the whole history as a new one. Keep the JSON text itself: decoded into arrays and encoded again, an empty object inside a tool call comes back as an empty list, and the API can then refuse the thinking that follows it. `parameters()` holds plain arrays, so it has the same limit.

A streamed turn's reply is only recorded when its stream ends, which for `toEventStream()` is after your controller returns, so save it from the stream's `onEnd()` (it runs after the thread records the reply):

```php
return $thread->sendStream(['role' => 'user', 'content' => $request->input('message')])
    ->onEnd(fn () => Cache::put("support-chat:{$user->id}", json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION), now()->addHour()))
    ->toEventStream();
```

To keep a conversation in your database instead, every turn locked and stored, see [stored conversations](./conversations.md).

## Long answers

With [`max_resumes`](./resumption.md) set, a turn that runs into `max_tokens` goes on by itself on a thread too, and `send()` gives you the whole reply. When it stops at that limit, or an enforced token budget runs out, the reply holds a token and the thread is paused. `send()` without a message goes on from there, for 24 hours, so a queued job can pick it up later from the thread's JSON:

```php
if ($thread->isPaused()) {
    $reply = $thread->send();
}
```

A new message ends the paused turn instead, and Claude still sees the text it was cut in.

## What it handles for you

When the API has lost the thread or it was continued elsewhere, the turn goes again as a new thread with the whole history. The API keeps the `system` prompt and `tools` a thread was created with, so a turn that would continue the thread with different ones throws a `LogicException` before anything is sent. It holds a thread to its `model`, `thinking` and `output_config` too, among others, and answers a changed one with a 400 (`thread_fingerprint_mismatch`), so give an output format when you build the thread.

A refusal isn't recorded, its message is taken back, and the next turn starts a new thread, as does a reply from one of your `ANTHROPIC_FALLBACK_MODELS`. Output that never matched its schema (`stop_reason` `schema_enforcement_failed`, on models later than Claude 5.5) is dropped the same way, but there the request was fine, so send the message again. A reply that ran out of tokens on a tool call starts a new thread too, without that call unless your message holds its result. The fallback models only step in on a turn that sends the whole history: a turn continuing a thread carries just its new messages, which another model can't answer. So when a continuing turn is refused and you have fallback models, send the same message again, and it goes as a new thread the fallbacks can take:

```php
$continuing = $thread->previousMessageId() !== null;
$reply = $thread->send($message);

if ($continuing && $reply->stop_reason === 'refusal' && ! empty(config('anthropic.fallback_models'))) {
    $reply = $thread->send($message);
}
```

In tests, `Anthropic::fake()` records each turn as a `create()`, or a `createStreamed()` for `sendStream()` (queue a `CreateStreamedResponse::fake()` for it), so you can assert what it sent:

```php
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Messages;

Anthropic::assertSent(Messages::class, fn (string $method, array $parameters): bool => ($parameters['thread']['type'] ?? null) === 'continue');
```

---

For forks, `append()`, `stopThreading()` and the full set of recoveries, see the [Message Threads page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/threads) or the [Messages reference](https://platform.claude.com/docs/en/api/beta/messages/create).
