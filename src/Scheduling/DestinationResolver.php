<?php

declare(strict_types=1);

namespace Laravel\Converse\Scheduling;

use Closure;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class DestinationResolver
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadCoordinator $coordinator,
    ) {}

    public function thread(Bot $bot, ThreadId $destination): Thread
    {
        if (str_starts_with($destination->channel, '@')) {
            return $this->directMessage($bot, $destination->connection, $destination->channel);
        }

        return $bot->thread(
            $destination->connection,
            $this->channel($bot, $destination->connection, $destination->channel),
            $destination->thread,
        );
    }

    protected function directMessage(Bot $bot, string $connection, string $username): Thread
    {
        $user = new User($this->user($bot, $connection, $username));
        $key = $this->coordinator->cacheKey('schedule-conversation', $connection, $user->id);
        $cached = $this->coordinator->store()->get($key);

        if (is_string($cached) && $cached !== '') {
            return $this->registrar->threadFor(ThreadId::decode($cached), $user, directMessage: true, bot: $bot->name);
        }

        $thread = $bot->sendDirectMessage($connection, $user);

        $this->coordinator->store()->put($key, $thread->threadId->encode(), $this->seconds());

        return $thread;
    }

    protected function channel(Bot $bot, string $connection, string $channel): string
    {
        if (! str_starts_with($channel, '#')) {
            return $channel;
        }

        return $this->remember('schedule-channel', $connection, $channel, function () use ($bot, $connection, $channel): string {
            $found = $this->find($bot, $connection, $channel);

            return $found instanceof ChannelId
                ? $found->channel
                : throw new InvalidBotException("Unable to resolve [{$channel}] on the [{$connection}] connection. A channel name resolves through the channels the bot may look up.");
        });
    }

    protected function user(Bot $bot, string $connection, string $username): string
    {
        if (! str_starts_with($username, '@')) {
            return $username;
        }

        return $this->remember('schedule-user', $connection, $username, function () use ($bot, $connection, $username): string {
            $found = $this->findUser($bot, $connection, $username);

            return $found instanceof User && $found->id !== ''
                ? $found->id
                : throw new InvalidBotException("Unable to resolve [{$username}] on the [{$connection}] connection. A username resolves through the people the bot may look up.");
        });
    }

    protected function find(Bot $bot, string $connection, string $name): ?ChannelId
    {
        $driver = $this->registrar->connectionFor($bot->name, $connection);

        return $driver instanceof SupportsFindChannels ? $driver->findChannel($name) : null;
    }

    protected function findUser(Bot $bot, string $connection, string $username): ?User
    {
        $driver = $this->registrar->connectionFor($bot->name, $connection);

        if (! $driver instanceof SupportsFindUsers) {
            throw new UnsupportedCapabilityException(sprintf(
                'The [%s] connection does not support %s.',
                $connection,
                Capability::FindUser->label(),
            ));
        }

        return $driver->findUser($username);
    }

    /**
     * @param  Closure(): string  $callback
     */
    protected function remember(string $prefix, string $connection, string $name, Closure $callback): string
    {
        $key = $this->coordinator->cacheKey($prefix, $connection, $name);
        $cached = $this->coordinator->store()->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $resolved = $callback();

        $this->coordinator->store()->put($key, $resolved, $this->seconds());

        return $resolved;
    }

    protected function seconds(): int
    {
        return max(1, (int) config('converse.schedules.resolution_ttl', 86400));
    }
}
