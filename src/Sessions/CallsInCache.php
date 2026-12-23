<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Sessions;

use Anthropic\Contracts\SessionCallRecordContract;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Keeps in the cache which of a session's tool calls ran, for every process that shares the store. It's what stops a call from
 * running twice, so it belongs in a store a deploy doesn't clear: `anthropic.session_tools.store`.
 */
class CallsInCache implements SessionCallRecordContract
{
    /**
     * A call can wait for a person, or run on, for days.
     */
    public const SECONDS = 2_592_000;

    public function __construct(private readonly Repository $cache) {}

    /**
     * On the store the config names, else the default one.
     */
    public static function make(): self
    {
        return new self(self::store());
    }

    /**
     * @internal for the queued runner
     */
    public static function store(): Repository
    {
        $store = config('anthropic.session_tools.store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    public function start(string $callId, array $state): bool
    {
        // with a time to live, which makes it atomic on every store that can be
        return $this->cache->add(self::key($callId), $state, self::SECONDS);
    }

    public function find(string $callId): ?array
    {
        $state = $this->cache->get(self::key($callId));

        /** @var array<string, mixed>|null */
        return is_array($state) ? $state : null;
    }

    public function put(string $callId, array $state): void
    {
        if (! $this->cache->put(self::key($callId), $state, self::SECONDS)) {
            // the result goes out all the same: a store can refuse one for its size
            report(new RuntimeException("The cache store didn't keep the state of the session tool call [{$callId}]."));
        }
    }

    private static function key(string $callId): string
    {
        return "anthropic:session-call:{$callId}";
    }
}
