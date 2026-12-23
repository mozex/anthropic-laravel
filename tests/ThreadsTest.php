<?php

declare(strict_types=1);

use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Responses\StreamResponse;
use Anthropic\Laravel\Threads\MessageThread;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class);

test('a thread over the facade sends each turn through it, and a streamed turn gets the package stream', function () {
    // the official SDK's thread example, replies with the IDs the API gives a thread
    $fake = Anthropic::fake([
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'content' => [Blocks::text('Hello!')]]),
        CreateStreamedResponse::fake(CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF', 'content' => [Blocks::text('Hello again!')]])),
    ]);

    $thread = Anthropic::messages()->thread(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'And again']);

    expect($stream)->toBeInstanceOf(StreamResponse::class)
        ->and($stream->finalText())->toBe('Hello again!')
        ->and($thread->previousMessageId())->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF')
        ->and($fake->sent(Messages::class)[1]->args()[0]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']);

    Anthropic::assertSent(Messages::class, fn (string $method, array $parameters): bool => ($parameters['thread']['type'] ?? null) === 'create');
});

test('a thread rebuilt from its parameters starts a new thread with the history', function () {
    $fake = Anthropic::fake([CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']), CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF'])]);

    $thread = Anthropic::messages()->thread(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $rebuilt = Anthropic::messages()->thread($thread->parameters());
    $rebuilt->send(['role' => 'user', 'content' => 'And again']);
    $sent = $fake->sent(Messages::class)[1]->args()[0];

    expect($sent['thread'])->toBe(['type' => 'create'])
        ->and(array_column($sent['messages'], 'role'))->toBe(['user', 'assistant', 'user']);
});

test('a thread kept as JSON in the cache goes on from its last reply, tools and all', function () {
    $fake = Anthropic::fake([
        CreateStreamedResponse::fake(CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])),
        CreateResponse::fake(['id' => 'msg_011CgZT9zeQfqX2AGTJXoTEF']),
    ]);
    $parameters = ['model' => 'claude-sonnet-5-6', 'max_tokens' => 1024, 'tools' => [Anthropic::tool(fn (string $location): string => '15 degrees', name: 'get_weather')]];
    $thread = Anthropic::messages()->thread($parameters);

    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello'])
        ->onEnd(fn () => Cache::put('support-chat:1', json_encode($thread->toArray()), now()->addHour()));
    iterator_to_array($stream);

    Anthropic::messages()->thread($parameters)->restore(Cache::get('support-chat:1'))->send(['role' => 'user', 'content' => 'And again']);

    expect($fake->sent(Messages::class)[1]->args()[0])
        ->toMatchArray(['thread' => ['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'], 'messages' => [['role' => 'user', 'content' => 'And again']]]);
});

test('a streamed turn saved from onEnd() has its reply, and a fork stays the package thread', function () {
    Anthropic::fake([CreateStreamedResponse::fake(CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'content' => [Blocks::text('Hello!')]]))]);
    $thread = Anthropic::messages()->thread(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024]);
    $saved = null;

    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello'])->onEnd(function () use ($thread, &$saved): void {
        $saved = $thread->parameters();
    });
    iterator_to_array($stream);

    expect(array_column($saved['messages'], 'role'))->toBe(['user', 'assistant'])
        ->and($thread->fork())->toBeInstanceOf(MessageThread::class);
});
