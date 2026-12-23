<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Events;

/**
 * An HTTP attempt to the Claude API is about to go out. Every value is a scalar or an array; the API key, a bearer token
 * and any header named like a credential are left out. Only a JSON body is decoded, never an upload. The body is whole, so
 * a listener that queues it can pass the queue's payload limit: dispatch a job with the fields you need.
 */
class RequestSending
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<array-key, mixed>|null  $body  the decoded JSON body, or null without one
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $method,
        public readonly string $uri,
        public readonly array $headers,
        public readonly ?array $body,
    ) {}
}
