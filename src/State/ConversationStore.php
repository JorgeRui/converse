<?php

declare(strict_types=1);

namespace Laravel\Converse\State;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\ConversationKey;
use RuntimeException;

class ConversationStore
{
    public const int RETENTION = 60 * 60 * 24 * 30;

    public const int DEDUPE_RETENTION = 600;

    public const int HISTORY_LIMIT = 100;

    public function __construct(protected Factory $cache) {}

    public function subscribe(ConversationKey $key): void
    {
        $this->store()->put("converse:sub:{$key}", true, self::RETENTION);
    }

    public function unsubscribe(ConversationKey $key): void
    {
        $this->store()->forget("converse:sub:{$key}");
    }

    public function isSubscribed(ConversationKey $key): bool
    {
        return (bool) $this->store()->get("converse:sub:{$key}", false);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ConversationKey $key): array
    {
        return (array) $this->store()->get("converse:state:{$key}", []);
    }

    public function putState(ConversationKey $key, string $name, mixed $value): void
    {
        $state = $this->state($key);

        $state[$name] = $value;

        $this->store()->put("converse:state:{$key}", $state, self::RETENTION);
    }

    public function forgetState(ConversationKey $key, string $name): void
    {
        $state = $this->state($key);

        unset($state[$name]);

        $this->store()->put("converse:state:{$key}", $state, self::RETENTION);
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

    public function lock(ConversationKey $key): Lock
    {
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The Converse cache store does not support locks.');
        }

        return $store->lock("converse:lock:{$key}", (int) config('converse.processing.lock_seconds'));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public function pushHistory(ConversationKey $key, array $message): void
    {
        $history = $this->history($key);

        $history[] = $message;

        $this->store()->put(
            "converse:history:{$key}",
            array_slice($history, -self::HISTORY_LIMIT),
            self::RETENTION,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(ConversationKey $key): array
    {
        return (array) $this->store()->get("converse:history:{$key}", []);
    }

    public function agentConversation(string $bot, ConversationKey $key, string $agent): ?string
    {
        $conversationId = $this->store()->get($this->agentConversationKey($bot, $key, $agent));

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(string $bot, ConversationKey $key, string $agent, string $conversationId): void
    {
        $this->store()->put($this->agentConversationKey($bot, $key, $agent), $conversationId, self::RETENTION);
    }

    protected function agentConversationKey(string $bot, ConversationKey $key, string $agent): string
    {
        return 'converse:agent:'.hash('sha256', $bot.':'.$key->encode().':'.$agent);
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
    public function consumeApproval(string $token, string $bot, ConversationKey $key, string $author): ?array
    {
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The Converse cache store does not support locks.');
        }

        return $store->lock("converse:approval-lock:{$token}", 10)->block(5, function () use ($token, $bot, $key, $author): ?array {
            $cacheKey = "converse:approval:{$token}";
            $continuation = $this->store()->get($cacheKey);

            if (! is_array($continuation)
                || ($continuation['bot'] ?? null) !== $bot
                || ($continuation['key'] ?? null) !== $key->encode()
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
