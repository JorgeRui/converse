<?php

declare(strict_types=1);

namespace Laravel\Converse\State;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Message;
use Laravel\Converse\ThreadId;
use RuntimeException;

class ThreadStore
{
    public const int RETENTION = 60 * 60 * 24 * 30;

    public const int DEDUPE_RETENTION = 600;

    public function __construct(protected Factory $cache) {}

    public function subscribe(ThreadId $threadId, ?string $bot = null): void
    {
        $this->store()->put($this->key('sub', $bot, $threadId->encode()), true, self::RETENTION);
    }

    public function unsubscribe(ThreadId $threadId, ?string $bot = null): void
    {
        $this->store()->forget($this->key('sub', $bot, $threadId->encode()));

        if ($bot !== null) {
            $this->store()->forget($this->key('sub', null, $threadId->encode()));
        }
    }

    public function isSubscribed(ThreadId $threadId, ?string $bot = null): bool
    {
        if ((bool) $this->store()->get($this->key('sub', $bot, $threadId->encode()), false)) {
            return true;
        }

        return $bot !== null
            && (bool) $this->store()->get($this->key('sub', null, $threadId->encode()), false);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ThreadId $threadId, ?string $bot = null): array
    {
        $key = $this->key('state', $bot, $threadId->encode());

        if ($bot !== null && ! $this->store()->has($key)) {
            return (array) $this->store()->get($this->key('state', null, $threadId->encode()), []);
        }

        return (array) $this->store()->get($key, []);
    }

    public function putState(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void
    {
        $this->withStateLock($threadId, $bot, function () use ($threadId, $name, $value, $bot): void {
            $state = $this->state($threadId, $bot);

            $state[$name] = $value;

            $this->store()->put($this->key('state', $bot, $threadId->encode()), $state, self::RETENTION);
        });
    }

    public function forgetState(ThreadId $threadId, string $name, ?string $bot = null): void
    {
        $this->withStateLock($threadId, $bot, function () use ($threadId, $name, $bot): void {
            $state = $this->state($threadId, $bot);

            unset($state[$name]);

            $this->store()->put($this->key('state', $bot, $threadId->encode()), $state, self::RETENTION);
        });
    }

    public function wasProcessed(string $connection, string $eventId, ?string $bot = null): bool
    {
        return $this->store()->has($this->key('dedupe', $bot, $connection, $eventId));
    }

    public function markProcessed(string $connection, string $eventId, ?string $bot = null): void
    {
        $this->store()->put($this->key('dedupe', $bot, $connection, $eventId), true, self::DEDUPE_RETENTION);
    }

    public function listenerOffset(string $connection): int
    {
        return (int) $this->store()->get($this->key('listener-offset', null, $connection), 0);
    }

    public function advanceListenerOffset(string $connection, int $offset): void
    {
        $this->lockProvider()->lock($this->key('listener-offset-lock', null, $connection), 10)->block(5, function () use ($connection, $offset): void {
            $key = $this->key('listener-offset', null, $connection);
            $current = (int) $this->store()->get($key, 0);

            $this->store()->forever($key, max($current, $offset));
        });
    }

    public function lock(ThreadId $threadId): Lock
    {
        return $this->lockProvider()->lock(
            $this->key('lock', null, $threadId->encode()),
            (int) config('converse.processing.concurrency.lock_seconds'),
        );
    }

    public function withThreadLock(ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lock($threadId)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(string $bot, ThreadId $threadId, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('concurrency-lock', $bot, $threadId->encode()), 10)
            ->block($this->waitSeconds(), $callback);
    }

    /**
     * @return array{scheduled: bool, claimed: bool, messages: array<int, Message>, owner: string|null}
     */
    public function concurrencyState(string $bot, ThreadId $threadId): array
    {
        $state = $this->store()->get($this->key('concurrency', $bot, $threadId->encode()));

        if (! is_array($state) || ! is_bool($state['scheduled'] ?? null) || ! is_array($state['messages'] ?? null)) {
            return ['scheduled' => false, 'claimed' => false, 'messages' => [], 'owner' => null];
        }

        $messages = array_values(array_filter(
            $state['messages'],
            fn (mixed $message): bool => $message instanceof Message,
        ));

        return [
            'scheduled' => $state['scheduled'],
            'claimed' => is_bool($state['claimed'] ?? null) ? $state['claimed'] : false,
            'messages' => $messages,
            'owner' => is_string($state['owner'] ?? null) ? $state['owner'] : null,
        ];
    }

    /**
     * @param  array{scheduled: bool, claimed: bool, messages: array<int, Message>, owner: string|null}  $state
     */
    public function putConcurrencyState(string $bot, ThreadId $threadId, array $state): void
    {
        $this->store()->put($this->key('concurrency', $bot, $threadId->encode()), $state, self::RETENTION);
    }

    public function forgetConcurrencyState(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->key('concurrency', $bot, $threadId->encode()));
    }

    protected function withStateLock(ThreadId $threadId, ?string $bot, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->key('state-lock', $bot, $threadId->encode()), 10)
            ->block($this->waitSeconds(), $callback);
    }

    public function steerEpoch(string $bot, ThreadId $threadId): int
    {
        return (int) $this->store()->get($this->key('steer', $bot, $threadId->encode()), 0);
    }

    public function bumpSteerEpoch(string $bot, ThreadId $threadId): void
    {
        $this->store()->put($this->key('steer', $bot, $threadId->encode()), $this->steerEpoch($bot, $threadId) + 1, self::RETENTION);
    }

    public function agentConversation(string $bot, ThreadId $threadId, string $agent): ?string
    {
        $conversationId = $this->store()->get($this->key('agent', $bot, $threadId->encode(), $agent));

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(string $bot, ThreadId $threadId, string $agent, string $conversationId): void
    {
        $this->store()->put($this->key('agent', $bot, $threadId->encode(), $agent), $conversationId, self::RETENTION);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $this->store()->put(
            $this->key('approval', null, $token),
            $continuation,
            (int) config('converse.processing.approval_ttl'),
        );
    }

    public function consumeApproval(string $token, string $bot, ThreadId $threadId, string $author): ?ApprovalContinuation
    {
        return $this->lockProvider()->lock($this->key('approval-lock', null, $token), 10)->block(5, function () use ($token, $bot, $threadId, $author): ?ApprovalContinuation {
            $cacheKey = $this->key('approval', null, $token);
            $continuation = $this->store()->get($cacheKey);

            if (! $continuation instanceof ApprovalContinuation
                || $continuation->bot !== $bot
                || $continuation->threadId !== $threadId->encode()
                || $continuation->author !== $author) {
                return null;
            }

            $this->store()->forget($cacheKey);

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

    protected function lockProvider(): LockProvider
    {
        $store = $this->store()->getStore();

        return $store instanceof LockProvider
            ? $store
            : throw new RuntimeException('The Converse cache store does not support locks.');
    }

    protected function store(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
