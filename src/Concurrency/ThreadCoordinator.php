<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\ValueObjects\ThreadId;
use RuntimeException;

class ThreadCoordinator
{
    public const int DEDUPE_TTL = 600;

    public function __construct(protected Factory $cache) {}

    public function wasProcessed(string $connection, string $eventId, ?string $bot = null): bool
    {
        return $this->cache()->has($this->key('dedupe', $bot, $connection, $eventId));
    }

    public function markProcessed(string $connection, string $eventId, ?string $bot = null): void
    {
        $this->cache()->put($this->key('dedupe', $bot, $connection, $eventId), true, self::DEDUPE_TTL);
    }

    public function listenerOffset(string $connection): int
    {
        return (int) $this->cache()->get($this->key('listener-offset', null, $connection), 0);
    }

    public function advanceListenerOffset(string $connection, int $offset): void
    {
        $this->lockProvider()->lock($this->key('listener-offset-lock', null, $connection), $this->lockSeconds())->block($this->waitSeconds(), function () use ($connection, $offset): void {
            $key = $this->key('listener-offset', null, $connection);
            $current = (int) $this->cache()->get($key, 0);

            $this->cache()->forever($key, max($current, $offset));
        });
    }

    public function lock(string $bot, ThreadId $threadId): Lock
    {
        return $this->lockProvider()->lock(
            $this->key('lock', $bot, $threadId->encode()),
            $this->lockSeconds(),
        );
    }

    public function withThreadLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lock($bot, $threadId)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('concurrency-lock', $bot, $threadId->encode()), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    public function scheduled(string $bot, ThreadId $threadId): bool
    {
        return $this->cache()->has($this->key('scheduled', $bot, $threadId->encode()));
    }

    public function markScheduled(string $bot, ThreadId $threadId, int $debounce = 0): void
    {
        $this->cache()->put($this->key('scheduled', $bot, $threadId->encode()), $this->microseconds(), $this->coordinationSeconds($debounce));
    }

    public function scheduledAt(string $bot, ThreadId $threadId): ?int
    {
        return $this->microsecondsAt($this->key('scheduled', $bot, $threadId->encode()));
    }

    public function markArrival(string $bot, ThreadId $threadId): void
    {
        $this->cache()->put($this->key('arrival', $bot, $threadId->encode()), $this->microseconds(), $this->coordinationSeconds());
    }

    public function arrivedAt(string $bot, ThreadId $threadId): ?int
    {
        return $this->microsecondsAt($this->key('arrival', $bot, $threadId->encode()));
    }

    public function clearScheduled(string $bot, ThreadId $threadId): void
    {
        $this->cache()->forget($this->key('scheduled', $bot, $threadId->encode()));
    }

    public function steered(string $bot, ThreadId $threadId): bool
    {
        return $this->cache()->has($this->key('steer', $bot, $threadId->encode()));
    }

    public function markSteered(string $bot, ThreadId $threadId): void
    {
        $this->cache()->put($this->key('steer', $bot, $threadId->encode()), true, $this->coordinationSeconds());
    }

    public function clearSteered(string $bot, ThreadId $threadId): void
    {
        $this->cache()->forget($this->key('steer', $bot, $threadId->encode()));
    }

    public function withMetaLock(ThreadId $threadId, ?string $bot, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('meta-lock', $bot, $threadId->encode()), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $this->cache()->put(
            $this->key('approval', null, $token),
            $continuation,
            config()->integer('converse.processing.approval_ttl'),
        );
    }

    public function consumeApproval(string $token, string $bot, ThreadId $threadId, string $author): ?ApprovalContinuation
    {
        return $this->lockProvider()->lock($this->key('approval-lock', null, $token), $this->lockSeconds())->block($this->waitSeconds(), function () use ($token, $bot, $threadId, $author): ?ApprovalContinuation {
            $cacheKey = $this->key('approval', null, $token);
            $continuation = $this->cache()->get($cacheKey);

            if (! $continuation instanceof ApprovalContinuation
                || $continuation->bot !== $bot
                || $continuation->threadId !== $threadId->encode()
                || $continuation->author !== $author) {
                return null;
            }

            $this->cache()->forget($cacheKey);

            return $continuation;
        });
    }

    protected function microseconds(): int
    {
        return (int) (microtime(true) * 1_000_000);
    }

    protected function microsecondsAt(string $key): ?int
    {
        $at = $this->cache()->get($key);

        return is_numeric($at) ? (int) $at : null;
    }

    protected function key(string $prefix, ?string $bot, string ...$parts): string
    {
        return "laravel_converse:{$prefix}:".($bot === null
            ? implode(':', $parts)
            : hash('sha256', implode(':', [$bot, ...$parts])));
    }

    protected function coordinationSeconds(int $debounce = 0): int
    {
        return $debounce + config()->integer('converse.processing.timeout') + $this->lockSeconds();
    }

    protected function waitSeconds(): int
    {
        return config()->integer('converse.processing.lock_wait');
    }

    protected function lockSeconds(): int
    {
        return config()->integer('converse.processing.lock_ttl');
    }

    protected function lockProvider(): LockProvider
    {
        $store = $this->cache()->getStore();
        $name = config('converse.cache.store') ?? config()->string('cache.default');

        return $store instanceof LockProvider
            ? $store
            : throw new RuntimeException("The [{$name}] cache store does not support locks.");
    }

    protected function cache(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
