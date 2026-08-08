<?php

declare(strict_types=1);

namespace Laravel\Converse\State;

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

    public const int HISTORY_LIMIT = 100;

    public const int CONCURRENCY_RETENTION = self::RETENTION;

    public function __construct(protected Factory $cache) {}

    public function subscribe(ThreadId $threadId): void
    {
        $this->store()->put("converse:sub:{$threadId}", true, self::RETENTION);
    }

    public function unsubscribe(ThreadId $threadId): void
    {
        $this->store()->forget("converse:sub:{$threadId}");
    }

    public function isSubscribed(ThreadId $threadId): bool
    {
        return (bool) $this->store()->get("converse:sub:{$threadId}", false);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ThreadId $threadId): array
    {
        return (array) $this->store()->get("converse:state:{$threadId}", []);
    }

    public function putState(ThreadId $threadId, string $name, mixed $value): void
    {
        $state = $this->state($threadId);

        $state[$name] = $value;

        $this->store()->put("converse:state:{$threadId}", $state, self::RETENTION);
    }

    public function forgetState(ThreadId $threadId, string $name): void
    {
        $state = $this->state($threadId);

        unset($state[$name]);

        $this->store()->put("converse:state:{$threadId}", $state, self::RETENTION);
    }

    public function dedupe(string $driver, string $eventId): bool
    {
        return $this->store()->add("converse:dedupe:{$driver}:{$eventId}", true, self::DEDUPE_RETENTION);
    }

    public function wasProcessed(string $driver, string $eventId): bool
    {
        return $this->store()->has("converse:dedupe:{$driver}:{$eventId}");
    }

    public function markProcessed(string $driver, string $eventId): void
    {
        $this->store()->put("converse:dedupe:{$driver}:{$eventId}", true, self::DEDUPE_RETENTION);
    }

    public function lock(ThreadId $threadId, ?int $seconds = null): Lock
    {
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The Converse cache store does not support locks.');
        }

        return $store->lock(
            "converse:lock:{$threadId}",
            $seconds ?? (int) config('converse.processing.concurrency.lock_seconds'),
        );
    }

    public function concurrencyLock(string $bot, ThreadId $threadId): Lock
    {
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The Converse cache store does not support locks.');
        }

        return $store->lock('converse:concurrency-lock:'.hash('sha256', $bot.':'.$threadId->encode()), 10);
    }

    /**
     * @return array{scheduled: bool, messages: array<int, array{id: string, message: Message}>}
     */
    public function concurrencyState(string $bot, ThreadId $threadId): array
    {
        $state = $this->store()->get($this->concurrencyStateKey($bot, $threadId));

        if (! is_array($state) || ! is_bool($state['scheduled'] ?? null) || ! is_array($state['messages'] ?? null)) {
            return ['scheduled' => false, 'messages' => []];
        }

        $messages = [];

        foreach ($state['messages'] as $entry) {
            if (is_array($entry)
                && is_string($entry['id'] ?? null)
                && ($entry['message'] ?? null) instanceof Message) {
                $messages[] = ['id' => $entry['id'], 'message' => $entry['message']];
            }
        }

        return ['scheduled' => $state['scheduled'], 'messages' => $messages];
    }

    /**
     * @param  array{scheduled: bool, messages: array<int, array{id: string, message: Message}>}  $state
     */
    public function putConcurrencyState(string $bot, ThreadId $threadId, array $state): void
    {
        $this->store()->put($this->concurrencyStateKey($bot, $threadId), $state, self::CONCURRENCY_RETENTION);
    }

    public function forgetConcurrencyState(string $bot, ThreadId $threadId): void
    {
        $this->store()->forget($this->concurrencyStateKey($bot, $threadId));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public function pushHistory(ThreadId $threadId, array $message): void
    {
        $history = $this->history($threadId);

        $history[] = $message;

        $this->store()->put(
            "converse:history:{$threadId}",
            array_slice($history, -self::HISTORY_LIMIT),
            self::RETENTION,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(ThreadId $threadId): array
    {
        return (array) $this->store()->get("converse:history:{$threadId}", []);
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
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The Converse cache store does not support locks.');
        }

        return $store->lock("converse:approval-lock:{$token}", 10)->block(5, function () use ($token, $bot, $threadId, $author): ?array {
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

    protected function store(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
