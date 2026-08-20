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

    public const int COORDINATION_TTL = 86400;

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

    public function lock(ThreadId $threadId): Lock
    {
        return $this->lockProvider()->lock(
            $this->key('lock', null, $threadId->encode()),
            $this->lockSeconds(),
        );
    }

    public function withThreadLock(ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lock($threadId)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('concurrency-lock', $bot, $threadId->encode()), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    public function withMetaLock(ThreadId $threadId, ?string $bot, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('meta-lock', $bot, $threadId->encode()), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    /**
     * @return array{scheduled: bool, claimed: bool, owner: string|null}
     */
    public function concurrencyState(string $bot, ThreadId $threadId): array
    {
        $state = $this->cache()->get($this->key('concurrency', $bot, $threadId->encode()));

        if (! is_array($state) || ! is_bool($state['scheduled'] ?? null)) {
            return ['scheduled' => false, 'claimed' => false, 'owner' => null];
        }

        return [
            'scheduled' => $state['scheduled'],
            'claimed' => is_bool($state['claimed'] ?? null) ? $state['claimed'] : false,
            'owner' => is_string($state['owner'] ?? null) ? $state['owner'] : null,
        ];
    }

    /**
     * @param  array{scheduled: bool, claimed: bool, owner: string|null}  $state
     */
    public function putConcurrencyState(string $bot, ThreadId $threadId, array $state): void
    {
        $this->cache()->put($this->key('concurrency', $bot, $threadId->encode()), $state, self::COORDINATION_TTL);
    }

    public function forgetConcurrencyState(string $bot, ThreadId $threadId): void
    {
        $this->cache()->forget($this->key('concurrency', $bot, $threadId->encode()));
    }

    public function steerEpoch(string $bot, ThreadId $threadId): int
    {
        return (int) $this->cache()->get($this->key('steer', $bot, $threadId->encode()), 0);
    }

    public function bumpSteerEpoch(string $bot, ThreadId $threadId): void
    {
        $this->cache()->put($this->key('steer', $bot, $threadId->encode()), $this->steerEpoch($bot, $threadId) + 1, self::COORDINATION_TTL);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $this->cache()->put(
            $this->key('approval', null, $token),
            $continuation,
            (int) config('converse.processing.approval_ttl'),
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

    protected function key(string $prefix, ?string $bot, string ...$parts): string
    {
        return "converse:{$prefix}:".($bot === null
            ? implode(':', $parts)
            : hash('sha256', implode(':', [$bot, ...$parts])));
    }

    protected function waitSeconds(): int
    {
        return (int) config('converse.processing.concurrency.wait_seconds');
    }

    protected function lockSeconds(): int
    {
        return (int) config('converse.processing.concurrency.lock_seconds');
    }

    protected function lockProvider(): LockProvider
    {
        $store = $this->cache()->getStore();
        $name = (string) (config('converse.cache.store') ?? config('cache.default'));

        return $store instanceof LockProvider
            ? $store
            : throw new RuntimeException("The [{$name}] cache store does not support locks.");
    }

    protected function cache(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
