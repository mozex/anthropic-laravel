<?php

declare(strict_types=1);

namespace Anthropic\Laravel\Support;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Credentials\TokenCache;
use Anthropic\Exceptions\OAuthException;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Keeps a workload identity token in the app's cache, encrypted, on the client's two-tier schedule, so one exchange
 * serves every request, job and worker sharing the store: PHP-FPM builds the client on every request and a queue
 * worker its named connections on every job, which an in-process cache alone would exchange again each time. One
 * process exchanges at a time (under a lock, when the store has them), since an identity token with a `jti` is good for
 * one exchange: while it does, the others go on with the stored token, and one without a token waits for it, and shares its
 * outcome, a failure too. One whose own exchange failed takes a token stored meanwhile. A failed refresh holds every process off for 10 seconds, as it does
 * this one. After a 401 another token takes the stored one's place, once there is one; when that exchange is refused, no
 * process asks for another in that token's place for 10 seconds. The process keeps its own copy too, used whenever the
 * store has none: no `APP_KEY`, a store out of reach or keeping nothing, a token without an expiry.
 *
 * @internal
 */
class CachedTokens extends TokenCache
{
    /**
     * How long a process without a token waits for the lock, which another's exchange holds for well under a second. A
     * store that fails without throwing looks the same as a lock that's taken, so every process waits this long there.
     */
    private const WAIT_SECONDS = 5;

    /**
     * How long it waits in all while the store shows an exchange running: longer than the exchange client's timeout.
     */
    private const EXCHANGE_SECONDS = 25;

    /**
     * How long a failed exchange answers for the processes that waited for it.
     */
    private const FAILED_SECONDS = 5;

    /**
     * @param  Closure(): Encrypter  $encrypter  resolved on first use, so a client builds in an app without a key
     * @param  int  $exchangeSeconds  how long one process's exchange holds the others off at most: longer than one takes, so
     *                                a process that still has the lock by then has died
     */
    public function __construct(
        TokenProviderContract $provider,
        private readonly Repository $cache,
        private readonly Closure $encrypter,
        private readonly string $key,
        private readonly int $exchangeSeconds = 21,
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
        $usable = $this->usable($refused);

        // another process's refresh failed moments ago: the kept token until it's tried again
        if ($usable !== null && $this->marked(':retry')) {
            return $usable;
        }

        // the exchange in this token's place was refused moments ago, and so would this one be: a 401 that isn't about the
        // token goes back at once, rather than behind every other request's
        if ($refused !== null && $this->marked($this->refusal($refused))) {
            return $refused;
        }

        $lock = $this->lock();
        $locked = $lock !== null && $this->quietly(fn (): mixed => $lock->get()) === true;
        // another process is exchanging: the kept token while it has more than 30 seconds left, else that process's
        $waited = $lock !== null && ! $locked;

        if ($waited && $usable !== null) {
            return $usable;
        }

        $locked = $locked || ($waited && $this->awaited($lock, $refused));

        try {
            // a token another process stored while this one waited
            $kept = $this->kept();

            if ($kept !== null && ! $this->due($kept[0], $kept[1]) && $kept[0]->token() !== $refused?->token()) {
                return $kept[0];
            }

            // or its refusal
            if ($refused !== null && $this->marked($this->refusal($refused))) {
                return $refused;
            }

            // or its failure: asking again, each process that waited would wait for the next one's too
            $failed = $waited ? $this->quietly(fn (): mixed => $this->cache->get($this->key.':failed')) : null;

            // Redis gives a number back as text
            if (is_numeric($failed)) {
                throw new OAuthException((int) $failed, "The token exchange this request waited for, another process's, failed with status {$failed}.");
            }

            return $this->exchange($usable, $refused, $locked ? $lock : null);
        } finally {
            if ($lock !== null && $locked) {
                $this->quietly(fn (): bool => $lock->release());
            }
        }
    }

    /**
     * The provider's new token, stored, the store showing the exchange while it runs and what became of it.
     *
     * @param  Lock|null  $lock  the lock it runs under, when there is one
     */
    private function exchange(?AccessToken $usable, ?AccessToken $refused, ?Lock $lock): AccessToken
    {
        if ($lock !== null) {
            // a little longer than the lock: the processes waiting for one that died take it one at a time, where without the
            // mark each would leave the wait and exchange beside the others
            $this->mark(':exchanging', $this->exchangeSeconds + 2, $lock->owner());
        }

        try {
            $token = parent::refresh($refused);
        } catch (Throwable $exception) {
            $stored = $this->usable($refused);

            // another process's exchange went through where this one's was refused
            if ($stored !== null && $stored->token() !== $usable?->token()) {
                return $stored;
            }

            $status = $exception instanceof OAuthException ? $exception->statusCode : null;

            if ($usable !== null) {
                $this->mark(':retry', self::RETRY_SECONDS);
            } elseif ($lock !== null && $status !== null) {
                $this->mark(':failed', self::FAILED_SECONDS, $status);
            }

            if ($refused !== null && $status !== null && ! in_array($status, [0, 429], true) && $status < 500) {
                $this->mark($this->refusal($refused), self::RETRY_SECONDS);
            }

            throw $exception;
        } finally {
            // its own mark only: an exchange longer than the lock can end beside the next one's
            if ($lock !== null) {
                $this->quietly(fn (): bool => $this->cache->get($this->key.':exchanging') === $lock->owner() && $this->cache->forget($this->key.':exchanging'));
            }
        }

        // a store that took no new token would give the refused one back; one that still works stays for the others
        $kept = $this->kept()[0] ?? null;

        if ($refused !== null && $kept?->token() === $refused->token()) {
            $this->quietly(fn (): bool => $this->cache->forget($this->key));
        }

        return $token;
    }

    /**
     * The kept token while it's still sent: not in its last 30 seconds, nor the one the API just refused.
     */
    private function usable(?AccessToken $refused): ?AccessToken
    {
        $kept = $this->kept();

        return $kept !== null && ! $this->expiring($kept[0]) && $kept[0]->token() !== $refused?->token() ? $kept[0] : null;
    }

    /**
     * Whether this process got the lock another one held: a few seconds of waiting, and longer only as long as the store
     * shows an exchange running, until a token is stored. A process that died exchanging looks like a slow one, so its mark
     * lasts no longer than an exchange can.
     */
    private function awaited(Lock $lock, ?AccessToken $refused): bool
    {
        $started = Date::now()->getTimestampMs();

        do {
            try {
                if ($lock->block(1) === true) {
                    return true;
                }
            } catch (LockTimeoutException) {
                // a second more, or not
            } catch (Throwable) {
                return false;
            }

            if ($this->usable($refused) !== null) {
                return false;
            }

            $seconds = (Date::now()->getTimestampMs() - $started) / 1000;
        } while ($seconds < self::WAIT_SECONDS || ($seconds < self::EXCHANGE_SECONDS && $this->marked(':exchanging')));

        return false;
    }

    /**
     * The mark of a token whose replacement was refused, never the token itself.
     */
    private function refusal(AccessToken $refused): string
    {
        return ':refused:'.hash('sha256', $refused->token());
    }

    private function mark(string $name, int $seconds, bool|int|string $value = true): void
    {
        $this->quietly(fn (): bool => $this->cache->put($this->key.$name, $value, $seconds));
    }

    private function marked(string $name): bool
    {
        return $this->quietly(fn (): bool => $this->cache->has($this->key.$name)) === true;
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

        return $store instanceof LockProvider ? $this->quietly(fn (): Lock => $store->lock($this->key.':refresh', $this->exchangeSeconds)) : null;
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
