<?php

declare(strict_types=1);

use Anthropic\Laravel\Events\RequestSending;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Resources\Agents;
use Anthropic\Resources\Environments;
use Anthropic\Resources\SessionEvents;
use Anthropic\Resources\SessionResources;
use Anthropic\Resources\Sessions;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

afterEach(fn () => Facade::clearResolvedInstances());

test('agents, environments and sessions go out through a connection of their own, under the beta', function () {
    config([
        'anthropic.http.laravel_client' => true,
        'anthropic.connections.reports' => ['api_key' => 'sk-ant-reports'],
    ]);
    Http::fake([
        '*/agents/*' => Http::response(AgentResponse::fake()->toArray()),
        '*/environments/*' => Http::response(EnvironmentResponse::fake()->toArray()),
        '*/sessions/*' => Http::response(SessionResponse::fake()->toArray()),
    ]);
    $connection = Anthropic::connection('reports');

    $connection->agents()->retrieve('agent_1');
    $connection->environments()->retrieve('env_1');
    $connection->sessions()->retrieve('sesn_1');

    Http::assertSentCount(3);
    Http::assertNotSent(fn ($request): bool => ! $request->hasHeader('x-api-key', 'sk-ant-reports') || ! $request->hasHeader('anthropic-beta', 'managed-agents-2026-04-01'));
});

test('no event keeps a repository\'s token, when a session starts and when it is replaced', function () {
    config(['anthropic.api_key' => 'sk-ant-test', 'anthropic.http.laravel_client' => true]);
    Http::fake([
        '*/resources/*' => Http::response(SessionResourceResponse::fake()->toArray()),
        '*/sessions' => Http::response(SessionResponse::fake()->toArray()),
    ]);
    $bodies = new ArrayObject;
    Event::listen(fn (RequestSending $event) => $bodies->append($event->body));

    Anthropic::sessions()->create([
        'agent' => 'agent_1',
        'environment_id' => 'env_1',
        'resources' => [['type' => 'github_repository', 'url' => 'https://github.com/example-org/example-repo', 'authorization_token' => 'ghp_exampletoken']],
    ]);
    Anthropic::sessions()->resources()->update('sesn_1', 'sesrsc_1', ['authorization_token' => 'ghp_exampletoken']);

    expect($bodies[0]['resources'][0]['authorization_token'])->toBe('********')
        ->and($bodies[1])->toBe(['authorization_token' => '********']);
    Http::assertSent(fn ($request): bool => ($request['authorization_token'] ?? null) === 'ghp_exampletoken');
});

test('a session is followed through a connection of its own, over Laravel\'s HTTP client', function () {
    config([
        'anthropic.http.laravel_client' => true,
        'anthropic.connections.reports' => ['api_key' => 'sk-ant-reports'],
    ]);
    $frames = fn (array ...$events): string => implode('', array_map(fn (array $event): string => "event: message\ndata: ".json_encode($event)."\n\n", $events));
    $sent = ['type' => 'user.message', 'id' => 'sevt_1', 'content' => [['type' => 'text', 'text' => 'Hello']]];
    $streams = [
        $frames([...$sent, 'processed_at' => '2026-03-15T10:00:00Z']),
        $frames(['type' => 'session.status_idle', 'id' => 'sevt_3', 'processed_at' => '2026-03-15T10:00:02Z', 'stop_reason' => ['type' => 'end_turn']]),
    ];
    $histories = [
        [],
        [['type' => 'agent.message', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:01Z', 'content' => [['type' => 'text', 'text' => 'Hi.']]]],
    ];
    Http::fake(function ($request) use (&$streams, &$histories, $sent) {
        return match (true) {
            $request->method() === 'POST' => Http::response(['data' => [[...$sent, 'processed_at' => null]]]),
            str_contains($request->url(), '/events/stream') => Http::response(array_shift($streams), 200, ['Content-Type' => 'text/event-stream']),
            str_contains($request->url(), '/events') => Http::response(['data' => array_shift($histories)]),
            default => Http::response(SessionResponse::fake()->toArray()),
        };
    });
    $given = [];

    foreach (Anthropic::connection('reports')->sessions()->events()->follow('sesn_1', ['event_deltas' => ['agent.message']], [$sent], fn () => null) as $event) {
        $given[] = [$event->id, $event->processedAt !== null, $event->text()];

        if ($event->type === 'session.status_idle') {
            break;
        }
    }

    expect($given)->toBe([['sevt_1', false, 'Hello'], ['sevt_1', true, 'Hello'], ['sevt_2', true, 'Hi.'], ['sevt_3', true, '']]);
    Http::assertSentCount(7);
    Http::assertNotSent(fn ($request): bool => ! $request->hasHeader('x-api-key', 'sk-ant-reports') || ! $request->hasHeader('anthropic-beta', 'managed-agents-2026-04-01'));
});

test('a job that follows a session is tested with the fake', function () {
    Anthropic::fake()->respondTo([SessionEvents::class, 'stream'], fn () => SessionEventStream::fake([
        ['type' => 'agent.message', 'id' => 'sevt_1', 'processed_at' => '2026-03-15T10:00:00Z', 'content' => [['type' => 'text', 'text' => 'Sales grew by 4%.']]],
        ['type' => 'session.status_idle', 'id' => 'sevt_2', 'processed_at' => '2026-03-15T10:00:01Z', 'stop_reason' => ['type' => 'end_turn']],
    ]));
    $text = [];

    foreach (Anthropic::sessions()->events()->follow('sesn_1', send: [['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'How were sales?']]]]) as $event) {
        if ($event->type === 'agent.message') {
            $text[] = $event->text();
        }

        if ($event->type === 'session.status_idle') {
            break;
        }
    }

    expect($text)->toBe(['Sales grew by 4%.']);
    Anthropic::assertSent(SessionEvents::class, fn (string $method, string $sessionId, array $parameters): bool => $method === 'send'
        && $parameters['events'][0]['content'][0]['text'] === 'How were sales?');
});

test('the fake answers for them, on every connection', function () {
    config(['anthropic.connections.reports' => ['api_key' => 'sk-ant-reports']]);
    Anthropic::fake([SessionResponse::fake(['id' => 'sesn_1', 'status' => 'running'])]);

    $session = Anthropic::connection('reports')->sessions()->create(['agent' => 'agent_1', 'environment_id' => 'env_1']);

    expect($session->id)->toBe('sesn_1')
        ->and($session->status)->toBe('running');
    Anthropic::assertSentOn('reports', Sessions::class, fn (string $method, array $parameters): bool => $method === 'create' && $parameters['agent'] === 'agent_1');
    Anthropic::assertNotSent(Agents::class);
    Anthropic::assertNotSent(Environments::class);
    Anthropic::assertNotSent(SessionEvents::class);
    Anthropic::assertNotSent(SessionResources::class);
});
