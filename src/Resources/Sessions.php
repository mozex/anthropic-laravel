<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Resources;

use Anthropic\Contracts\Resources\SessionResourcesContract;
use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Laravel\AnthropicManager;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Generator;
use SensitiveParameter;

/**
 * A connection's Sessions resource, whose `events()` run an agent's tools the Laravel way. The PHP client's resource gets every
 * call, a fake's resource assertions included.
 *
 * @mixin \Anthropic\Resources\Sessions
 */
class Sessions implements SessionsContract
{
    /**
     * @param  string  $connection  the connection's name, for the events its tool runners dispatch
     */
    public function __construct(
        private readonly SessionsContract $sessions,
        private readonly string $connection = AnthropicManager::DEFAULT,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): SessionListResponse
    {
        return $this->sessions->list($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        /** @var Generator<int, SessionResponse, mixed, void> */
        return $this->sessions->iterate($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function create(#[SensitiveParameter] array $parameters): SessionResponse
    {
        return $this->sessions->create($parameters);
    }

    public function retrieve(string $sessionId): SessionResponse
    {
        return $this->sessions->retrieve($sessionId);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $sessionId, array $parameters): SessionResponse
    {
        return $this->sessions->update($sessionId, $parameters);
    }

    public function archive(string $sessionId): SessionResponse
    {
        return $this->sessions->archive($sessionId);
    }

    public function delete(string $sessionId): DeletedSessionResponse
    {
        return $this->sessions->delete($sessionId);
    }

    public function resources(): SessionResourcesContract
    {
        return $this->sessions->resources();
    }

    /**
     * Sends a session its events, lists and follows them, and answers its tool calls.
     */
    public function events(): SessionEvents
    {
        return new SessionEvents($this->sessions, $this->connection);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->sessions->{$method}(...$parameters);
    }
}
