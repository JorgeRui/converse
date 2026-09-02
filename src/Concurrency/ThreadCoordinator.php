<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Exceptions\UnsupportedCacheStoreException;
use Laravel\Converse\ValueObjects\ThreadId;

class ThreadCoordinator
{
    public function __construct(protected Factory $cache) {}

    public function cacheKey(string $prefix, string ...$parts): string
    {
        return $this->key($prefix, null, ...$parts);
    }

    public function wasProcessed(string $connection, string $eventId, string $bot): bool
    {
        return $this->store()->has($this->key('dedupe', $bot, $connection, $eventId));
    }

    public function markProcessed(string $connection, string $eventId, string $bot): void
    {
        $this->store()->put($this->key('dedupe', $bot, $connection, $eventId), true, $this->dedupeSeconds());
    }

    public function lock(string $bot, ThreadId $threadId): Lock
    {
        return $this->lockProvider()->lock($this->threadKey('lock', $bot, $threadId), $this->lockSeconds());
    }

    public function withThreadLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lock($bot, $threadId)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->threadKey('concurrency-lock', $bot, $threadId), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    public function scheduled(string $bot, ThreadId $threadId): bool
    {
        return $this->store()->has($this->threadKey('scheduled', $bot, $threadId));
    }

    public function markScheduled(string $bot, ThreadId $threadId, int $debounce): void
    {
        $this->store()->put($this->threadKey('scheduled', $bot, $threadId), $this->arrivals($bot, $threadId), $this->coordinationSeconds($debounce));
    }

    public function scheduledArrivals(string $bot, ThreadId $threadId): ?int
    {
        return $this->counter($this->threadKey('scheduled', $bot, $threadId));
    }

    public function markArrival(string $bot, ThreadId $threadId): void
    {
        $this->store()->put($this->threadKey('arrival', $bot, $threadId), $this->arrivals($bot, $threadId) + 1, $this->coordinationSeconds());
    }

    public function arrivals(string $bot, ThreadId $threadId): int
    {
        return $this->counter($this->threadKey('arrival', $bot, $threadId)) ?? 0;
    }

    public function clearScheduled(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->threadKey('scheduled', $bot, $threadId));
    }

    public function failures(string $bot, ThreadId $threadId): int
    {
        return $this->counter($this->threadKey('failure', $bot, $threadId)) ?? 0;
    }

    public function markFailure(string $bot, ThreadId $threadId): int
    {
        $failures = $this->failures($bot, $threadId) + 1;

        $this->store()->put($this->threadKey('failure', $bot, $threadId), $failures, $this->coordinationSeconds());

        return $failures;
    }

    public function clearFailures(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->threadKey('failure', $bot, $threadId));
    }

    public function steered(string $bot, ThreadId $threadId): bool
    {
        return $this->store()->has($this->threadKey('steer', $bot, $threadId));
    }

    public function markSteered(string $bot, ThreadId $threadId): void
    {
        $this->store()->put($this->threadKey('steer', $bot, $threadId), true, $this->coordinationSeconds());
    }

    public function clearSteered(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->threadKey('steer', $bot, $threadId));
    }

    public function withMetaLock(ThreadId $threadId, ?string $bot, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->threadKey('meta-lock', $bot, $threadId), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $this->store()->put(
            $this->tokenKey('approval', $token),
            $continuation,
            (int) config('converse.processing.approval_ttl'),
        );
    }

    public function consumeApproval(string $token, string $bot, ThreadId $threadId, string $user): ?ApprovalContinuation
    {
        return $this->lockProvider()->lock($this->tokenKey('approval-lock', $token), $this->lockSeconds())->block($this->waitSeconds(), function () use ($token, $bot, $threadId, $user): ?ApprovalContinuation {
            $cacheKey = $this->tokenKey('approval', $token);
            $continuation = $this->store()->get($cacheKey);

            if (! $continuation instanceof ApprovalContinuation
                || $continuation->bot !== $bot
                || $continuation->threadId !== $threadId->encode()
                || ($continuation->user !== null && $continuation->user !== $user)) {
                return null;
            }

            $this->store()->forget($cacheKey);

            return $continuation;
        });
    }

    protected function counter(string $key): ?int
    {
        $count = $this->store()->get($key);

        return is_numeric($count) ? (int) $count : null;
    }

    protected function threadKey(string $prefix, ?string $bot, ThreadId $threadId): string
    {
        return $this->key($prefix, $bot, $threadId->encode());
    }

    protected function key(string $prefix, ?string $bot, string ...$parts): string
    {
        return "laravel_converse:{$prefix}:".hash('sha256', implode(':', [$bot ?? '', ...$parts]));
    }

    protected function tokenKey(string $prefix, string $token): string
    {
        return $this->key($prefix, null, $token);
    }

    protected function coordinationSeconds(int $debounce = 0): int
    {
        return $debounce + (int) config('converse.processing.timeout') + $this->lockSeconds();
    }

    protected function dedupeSeconds(): int
    {
        return max(1, (int) config('converse.processing.dedupe_ttl'));
    }

    protected function waitSeconds(): int
    {
        return (int) config('converse.processing.lock_wait');
    }

    protected function lockSeconds(): int
    {
        return (int) config('converse.processing.lock_ttl');
    }

    protected function lockProvider(): LockProvider
    {
        $store = $this->store()->getStore();
        $name = config('converse.cache.store') ?? config()->string('cache.default');

        return $store instanceof LockProvider
            ? $store
            : throw new UnsupportedCacheStoreException("The [{$name}] cache store does not support locks.");
    }

    public function store(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
