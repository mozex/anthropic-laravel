---
title: Stored Conversations
weight: 2
---

A stored conversation keeps every message in your database, as the exact JSON the API takes back, so a chat carries on across requests and queued jobs. Claude's thinking (with its signature), tool and server tool blocks and compaction replay as they came. Publish and run the migration first:

```bash
php artisan vendor:publish --tag=anthropic-conversation-migrations
php artisan migrate
```

## Starting and continuing

Add the trait to the model that owns conversations:

```php
use Anthropic\Laravel\Conversations\HasClaudeConversations;

class User extends Authenticatable
{
    use HasClaudeConversations;
}
```

Start one with `create()`'s fields, then send turns:

```php
$conversation = $request->user()->startClaudeConversation([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'system' => 'You help customers of '.config('app.name').'.',
]);

$reply = $conversation->send('My order hasn\'t arrived.');
```

A later request picks it up again:

```php
$conversation = $request->user()->claudeConversations()->findOrFail($id);

$reply = $conversation->send($request->input('message'));
```

Each turn stores its new messages and the reply in `anthropic_conversation_messages`, with the reply's ID, model and stop reason beside the content. `$conversation->messages` lists them in order, `content` decoded, and the content columns are `longText`, never `json`, since a database that reorders the keys changes the request's bytes and misses the prompt cache. `Conversation::start($parameters, $owner, $mode, $connection)` takes the owner as its second argument (null for none), and `connection:` names the Anthropic connection its turns go through.

A conversation is kept on its owner's database connection, so when the owner model sets a `$connection` of its own, run the migration there. Returned as JSON, a conversation leaves out its `state` column, which holds the system prompt and the tools' definitions.

## Replay or thread

By default each turn sends the whole history, which works on every platform. Add a top-level `'cache_control' => ['type' => 'ephemeral']` to the fields and each turn caches the history for the next. With `Conversation::THREAD`, the API keeps the history instead (the message threads beta), so each turn sends only its new messages. The history is still stored, and a thread the API has lost is sent again from it; a request the API can't thread goes on with the whole history from then on. A thread keeps the `system` and `tools` it started with, so start a threaded conversation with its tools:

```php
use Anthropic\Laravel\Conversations\Conversation;

$conversation = $user->startClaudeConversation($parameters, Conversation::THREAD);
```

## Streaming and tools

```php
return $conversation->stream($request->input('message'))->toEventStream();
```

The turn is stored when the stream ends, with what arrived when it ends early (your message alone, with an output format or a strict tool, since what arrived may not match the schema), and the next turn sends that turn again. A tool call or a web search the stream was cut off in stays in its row, but isn't sent again without a result, which the API would refuse. `runTools()` runs the tool runner over the conversation and stores every turn. The tools' definitions stay with the conversation, since a history with tool calls needs them, but their handlers don't, so pass the tools on every run:

```php
$reply = $conversation->runTools([LookupOrder::class], 'Where is order 1234?');
```

A plain `send()` after that can get a reply that calls a tool. Nothing answers it for you, not even a later `runTools()`, so send the result back yourself, a user message holding its `tool_result` blocks, or keep tool conversations on `runTools()`. A run that fails partway, an overloaded API say, keeps the turns it finished: their tools have run and their replies were billed. Call `runTools()` again without a message to go on. A run that fails before its first reply stores nothing, so send its message again. A run Claude refuses stores nothing either, at its first reply or after a few tools have run: a refused message left in the history gets every later turn refused too. Check the reply's `stop_reason` for `refusal` and have the user rephrase, but note that Claude no longer knows of the tools that had already run, and may run them again.

A reply whose `stop_reason` is `schema_enforcement_failed`, on models later than Claude 5.5, is dropped alone. When the run got a reply before it, because a tool ran or a server tool paused the turn, call `runTools()` without a message, and no tool runs twice. Otherwise its message was taken back, as `send()` and `stream()` take theirs back, so send it again.

The third argument holds fields for that run only, such as `['max_tokens' => 4096]`; a threaded conversation can't take a `system` there, since a thread keeps the one it started with. The API holds a thread to its first `model`, `tool_choice`, `thinking`, `output_config`, `context_management` and betas as well, and refuses a turn that brings another, so set those when the conversation starts.

An MCP server's `authorization_token` is never stored with the conversation. Give `mcp_servers` with each turn instead: `$conversation->send($message, ['mcp_servers' => [$server->toArray()]])`.

## Concurrent turns

Each turn locks its conversation on the cache, so a second request for the same conversation waits for the first, up to `wait_seconds`, then throws a `LockTimeoutException`. Lock on a store every server shares (`ANTHROPIC_CONVERSATIONS_LOCK_STORE=redis`), and set `ANTHROPIC_CONVERSATIONS_LOCK_SECONDS` above your longest turn: a tool run's every request, or a stream read to its end. When a turn outlasts its lock and another one starts, they never write over each other: the second of the two to finish throws `ConversationChanged` and stores nothing, though its request was made and billed.

## Forks

```php
$branch = $conversation->fork(at: 4);
```

`fork()` makes a new conversation with this one's fields and history, or its first four messages with `at:`, its `forked_from_id` pointing back. Its first turn starts on its own, a new thread in thread mode. Between a tool call and its results, `at:` leaves the call waiting, so the branch's next message has to be the `tool_result` blocks answering it: the API refuses anything else.

## Pruning

Conversations untouched for `ANTHROPIC_CONVERSATIONS_PRUNE_DAYS` days are pruned with their messages (0, the default, keeps them all). `model:prune` without `--model` only looks in `app/Models`, so name the model:

```php
use Anthropic\Laravel\Conversations\Conversation;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [Conversation::class]])->daily();
```

## Testing

Every turn goes through `Anthropic::messages()`, so `Anthropic::fake()` scripts the replies and its assertions see each request. The tables still have to exist: run the published migration in your tests, with `RefreshDatabase` say.

For the state a conversation is stored from, and how a thread is rebuilt from JSON, see the [Message Threads page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/threads#storing-a-thread) or the [prompt caching guide](https://platform.claude.com/docs/en/build-with-claude/prompt-caching).
