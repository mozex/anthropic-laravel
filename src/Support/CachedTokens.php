<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Support;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Credentials\TokenCache;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Keeps a workload identity token in the app's cache, encrypted, on the client's two-tier schedule, so one exchange
 * serves every request, job and worker sharing the store: PHP-FPM builds the client on every request and a queue
 * worker its named connections on every job, which an in-process cache alone would exchange again each time. One
 * process exchanges at a time (under a lock, when the store has them), since an identity token with a `jti` is good for
 * one exchange: while it does, the others go on with the stored token, and one without a token waits for it. A failed
 * refresh holds every process off for 10 seconds, as it does this one. After a 401 another token takes the stored one's
 * place, once there is one. The process keeps its own copy too, used whenever the store has none: no `APP_KEY`, a store
 * out of reach or keeping nothing, a token without an expiry.
 *
 * @internal
 */
class CachedTokens extends TokenCache
{
    /**
     * How long one process's exchange holds the others off at most: longer than the exchange client's timeout.
     */
    private const LOCK_SECONDS = 30;

    /**
     * How long a process without a token waits for another's exchange, which takes well under a second.
     */
    private const WAIT_SECONDS = 5;

    /**
     * @param  Closure(): Encrypter  $encrypter  resolved on first use, so a client builds in an app without a key
     */
    public function __construct(
        TokenProviderContract $provider,
        private readonly Repository $cache,
        private readonly Closure $encrypter,
        private readonly string $key,
    ) {
        parent::__construct($provider);
    }

    public function invalidate(): void
    {
        parent::invalidate();
        $this->quietly(fn (): bool => $this->cache->forget($this->key));
    }

    protected function kept(): ?array
    {
        $encrypter = $this->encrypter();
        $data = $encrypter === null ? null : $this->quietly(function () use ($encrypter): mixed {
            $stored = $this->cache->get($this->key);

            return is_string($stored) ? $encrypter->decrypt($stored) : null;
        });

        // none stored (none can be, the store is out of reach or kept nothing, a key rotated): the process's own
        return is_array($data) && is_string($data['token'] ?? null) && is_int($data['expires_at'] ?? null) && is_int($data['fetched_at'] ?? null)
            ? [new AccessToken($data['token'], $data['expires_at']), $data['fetched_at']]
            : parent::kept();
    }

    protected function keep(AccessToken $token, int $fetchedAt): void
    {
        parent::keep($token, $fetchedAt);
        $encrypter = $this->encrypter();
        // until its last 30 seconds, when it's no longer sent; a token without an expiry stays in the process, since
        // the store would keep it past its life
        $seconds = $token->expiresAt === null ? 0 : $token->expiresAt - self::MANDATORY_SECONDS - $this->now();

        if ($encrypter !== null && $seconds > 0) {
            $this->quietly(fn (): bool => $this->cache->put($this->key, $encrypter->encrypt(['token' => $token->token(), 'expires_at' => $token->expiresAt, 'fetched_at' => $fetchedAt]), $seconds));
        }
    }

    protected function refresh(?AccessToken $refused = null): AccessToken
    {
        $kept = $this->kept();
        $usable = $kept !== null && ! $this->expiring($kept[0]) && $kept[0]->token() !== $refused?->token() ? $kept[0] : null;

        // another process's refresh failed moments ago: the kept token until it's tried again
        if ($usable !== null && $this->quietly(fn (): bool => $this->cache->has($this->key.':retry')) === true) {
            return $usable;
        }

        $lock = $this->lock();
        // another process is exchanging: the kept token while it has more than 30 seconds left, else that process's
        $locked = $lock !== null && $this->quietly(fn (): bool => $lock->get() || ($usable === null && $lock->block(self::WAIT_SECONDS))) === true;

        if ($lock !== null && ! $locked && $usable !== null) {
            return $usable;
        }

        try {
            // a token another process stored while this one waited
            $kept = $this->kept();

            if ($kept !== null && ! $this->due($kept[0], $kept[1]) && $kept[0]->token() !== $refused?->token()) {
                return $kept[0];
            }

            $token = parent::refresh($refused);

            // a store that took no new token would give the refused one back; one that still works stays for the others
            if ($refused !== null) {
                $stored = $this->kept();

                if ($stored !== null && $stored[0]->token() === $refused->token()) {
                    $this->quietly(fn (): bool => $this->cache->forget($this->key));
                }
            }

            return $token;
        } catch (Throwable $exception) {
            if ($usable !== null) {
                $this->quietly(fn (): bool => $this->cache->put($this->key.':retry', true, self::RETRY_SECONDS));
            }

            throw $exception;
        } finally {
            if ($lock !== null && $locked) {
                $this->quietly(fn (): bool => $lock->release());
            }
        }
    }

    /**
     * The app's clock, which `Date::setTestNow()` and a test's `travel()` move.
     */
    protected function now(): int
    {
        return Date::now()->getTimestamp();
    }

    /**
     * The lock one process refreshes under; none when nothing can be stored (no encrypter) or the store has no locks.
     */
    private function lock(): ?Lock
    {
        $store = $this->encrypter() === null ? null : $this->quietly($this->cache->getStore(...));

        return $store instanceof LockProvider ? $this->quietly(fn (): Lock => $store->lock($this->key.':refresh', self::LOCK_SECONDS)) : null;
    }

    private function encrypter(): ?Encrypter
    {
        return $this->quietly($this->encrypter);
    }

    /**
     * The callback's result, or null when it throws: the cache is a convenience, never a reason a request fails.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult|null
     */
    private function quietly(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }
}
