<?php

declare(strict_types=1);

namespace Laravel\Converse\State;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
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
        $this->store()->put($this->subscriptionKey($threadId, $bot), true, self::RETENTION);
    }

    public function unsubscribe(ThreadId $threadId, ?string $bot = null): void
    {
        $this->store()->forget($this->subscriptionKey($threadId, $bot));

        if ($bot !== null) {
            $this->store()->forget($this->subscriptionKey($threadId, null));
        }
    }

    public function isSubscribed(ThreadId $threadId, ?string $bot = null): bool
    {
        if ((bool) $this->store()->get($this->subscriptionKey($threadId, $bot), false)) {
            return true;
        }

        return $bot !== null
            && (bool) $this->store()->get($this->subscriptionKey($threadId, null), false);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ThreadId $threadId, ?string $bot = null): array
    {
        $key = $this->stateKey($threadId, $bot);

        if ($bot !== null && ! $this->store()->has($key)) {
            return (array) $this->store()->get($this->stateKey($threadId, null), []);
        }

        return (array) $this->store()->get($key, []);
    }

    public function putState(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void
    {
        $state = $this->state($threadId, $bot);

        $state[$name] = $value;

        $this->store()->put($this->stateKey($threadId, $bot), $state, self::RETENTION);
    }

    public function forgetState(ThreadId $threadId, string $name, ?string $bot = null): void
    {
        $state = $this->state($threadId, $bot);

        unset($state[$name]);

        $this->store()->put($this->stateKey($threadId, $bot), $state, self::RETENTION);
    }

    public function wasProcessed(string $connection, string $eventId, ?string $bot = null): bool
    {
        return $this->store()->has($this->processedKey($connection, $eventId, $bot));
    }

    public function markProcessed(string $connection, string $eventId, ?string $bot = null): void
    {
        $this->store()->put($this->processedKey($connection, $eventId, $bot), true, self::DEDUPE_RETENTION);
    }

    public function listenerOffset(string $connection): int
    {
        return (int) $this->store()->get("converse:listener-offset:{$connection}", 0);
    }

    public function advanceListenerOffset(string $connection, int $offset): void
    {
        $this->lockProvider()->lock("converse:listener-offset-lock:{$connection}", 10)->block(5, function () use ($connection, $offset): void {
            $key = "converse:listener-offset:{$connection}";
            $current = (int) $this->store()->get($key, 0);

            $this->store()->forever($key, max($current, $offset));
        });
    }

    public function lock(ThreadId $threadId): Lock
    {
        return $this->lockProvider()->lock(
            "converse:lock:{$threadId}",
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
            ->lock('converse:concurrency-lock:'.hash('sha256', $bot.':'.$threadId->encode()), 10)
            ->block($this->waitSeconds(), $callback);
    }

    /**
     * @return array{scheduled: bool, claimed: bool, messages: array<int, Message>, owner: string|null}
     */
    public function concurrencyState(string $bot, ThreadId $threadId): array
    {
        $state = $this->store()->get($this->concurrencyStateKey($bot, $threadId));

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
        $this->store()->put($this->concurrencyStateKey($bot, $threadId), $state, self::RETENTION);
    }

    public function forgetConcurrencyState(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->concurrencyStateKey($bot, $threadId));
    }

    public function steerEpoch(string $bot, ThreadId $threadId): int
    {
        return (int) $this->store()->get($this->steerKey($bot, $threadId), 0);
    }

    public function bumpSteerEpoch(string $bot, ThreadId $threadId): void
    {
        $this->store()->put($this->steerKey($bot, $threadId), $this->steerEpoch($bot, $threadId) + 1, self::RETENTION);
    }

    protected function steerKey(string $bot, ThreadId $threadId): string
    {
        return 'converse:steer:'.hash('sha256', $bot.':'.$threadId->encode());
    }

    public function agentConversation(string $bot, ThreadId $threadId, string $agent): ?string
    {
        $conversationId = $this->store()->get($this->agentConversationKey($bot, $threadId, $agent));

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(string $bot, ThreadId $threadId, string $agent, string $conversationId): void
    {
        $this->store()->put($this->agentConversationKey($bot, $threadId, $agent), $conversationId, self::RETENTION);
    }

    protected function agentConversationKey(string $bot, ThreadId $threadId, string $agent): string
    {
        return 'converse:agent:'.hash('sha256', $bot.':'.$threadId->encode().':'.$agent);
    }

    protected function concurrencyStateKey(string $bot, ThreadId $threadId): string
    {
        return 'converse:concurrency:'.hash('sha256', $bot.':'.$threadId->encode());
    }

    protected function stateKey(ThreadId $threadId, ?string $bot): string
    {
        return $bot === null
            ? "converse:state:{$threadId}"
            : 'converse:state:'.hash('sha256', $bot.':'.$threadId->encode());
    }

    protected function subscriptionKey(ThreadId $threadId, ?string $bot): string
    {
        return $bot === null
            ? "converse:sub:{$threadId}"
            : 'converse:sub:'.hash('sha256', $bot.':'.$threadId->encode());
    }

    protected function processedKey(string $connection, string $eventId, ?string $bot): string
    {
        return $bot === null
            ? "converse:dedupe:{$connection}:{$eventId}"
            : 'converse:dedupe:'.hash('sha256', $bot.':'.$connection.':'.$eventId);
    }

    /**
     * @param  array<string, mixed>  $continuation
     */
    public function putApproval(string $token, array $continuation): void
    {
        $this->store()->put(
            "converse:approval:{$token}",
            $continuation,
            (int) config('converse.processing.approval_ttl'),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function consumeApproval(string $token, string $bot, ThreadId $threadId, string $author): ?array
    {
        return $this->lockProvider()->lock("converse:approval-lock:{$token}", 10)->block(5, function () use ($token, $bot, $threadId, $author): ?array {
            $cacheKey = "converse:approval:{$token}";
            $continuation = $this->store()->get($cacheKey);

            if (! is_array($continuation)
                || ($continuation['bot'] ?? null) !== $bot
                || ($continuation['threadId'] ?? null) !== $threadId->encode()
                || ($continuation['author'] ?? null) !== $author) {
                return null;
            }

            $this->store()->forget($cacheKey);

            return $continuation;
        });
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
