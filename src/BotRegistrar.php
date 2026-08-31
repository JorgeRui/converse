<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Traits\Macroable;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\BotNotRegisteredException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class BotRegistrar
{
    use Macroable;

    /**
     * @var array<string, Bot>
     */
    protected array $bots = [];

    protected ?ConverseFake $fake = null;

    public function __construct(protected ConverseManager $manager) {}

    /**
     * @param  class-string|Closure  ...$handlers
     */
    public function bot(string $name, string|Closure ...$handlers): Bot
    {
        if (isset($this->bots[$name])) {
            if ($handlers !== [] && array_values($handlers) !== $this->bots[$name]->registered) {
                throw new InvalidBotException("Bot [{$name}] has already been registered with a different handler.");
            }

            return $this->bots[$name];
        }

        return $this->bots[$name] = new Bot($name, ...$handlers);
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    public function agent(string $name, string|Closure $agent): Bot
    {
        if (isset($this->bots[$name])) {
            if ($agent !== ($this->bots[$name]->registered[0] ?? null)) {
                throw new InvalidBotException("Bot [{$name}] has already been registered with a different handler.");
            }

            return $this->bots[$name];
        }

        return $this->bots[$name] = Bot::agent($name, $agent);
    }

    public function has(string $name): bool
    {
        return isset($this->bots[$name]);
    }

    public function registered(string $name): Bot
    {
        return $this->bots[$name] ?? throw new BotNotRegisteredException("Bot [{$name}] is not registered.");
    }

    /**
     * @return array<string, Bot>
     */
    public function bots(): array
    {
        return $this->bots;
    }

    public function tools(): Toolset
    {
        return Toolset::everything();
    }

    public function connection(string $name): Driver
    {
        return $this->fake ?? $this->manager->instance($name);
    }

    public function connectionFor(string $bot, string $name): Driver
    {
        $connections = $this->registered($bot)->connectionNames();

        if (! in_array($name, $connections, true)) {
            throw new InvalidBotException("Bot [{$bot}] is not bound to the [{$name}] connection.");
        }

        return $this->connection($name);
    }

    protected function driverFor(?string $bot, string $connection): Driver
    {
        return $bot === null
            ? $this->connection($connection)
            : $this->connectionFor($bot, $connection);
    }

    public function extend(string $driver, Closure $callback): void
    {
        $this->manager->extend($driver, $callback);
    }

    public function fake(): ConverseFake
    {
        return $this->fake ??= new ConverseFake;
    }

    public function channelFor(ChannelId $channelId, ?User $user = null, bool $directMessage = false, ?string $bot = null): Channel
    {
        return new Channel(
            $channelId,
            $this->driverFor($bot, $channelId->connection),
            Container::getInstance()->make(ConversationStore::class),
            $user,
            $directMessage,
            $bot,
        );
    }

    public function threadFor(ThreadId $threadId, ?User $user = null, bool $directMessage = false, ?string $bot = null, ?string $messageId = null): Thread
    {
        return new Thread(
            $threadId,
            $this->driverFor($bot, $threadId->connection),
            Container::getInstance()->make(ConversationStore::class),
            $user,
            $directMessage,
            $bot,
            $messageId,
        );
    }

    public function sendDirectMessage(string $connection, User|string $recipient, ?string $bot = null): Thread
    {
        $driver = $this->driverFor($bot, $connection);

        if (! $driver instanceof SupportsCreateDirectMessages) {
            throw new UnsupportedCapabilityException(sprintf(
                'The [%s] connection does not support %s.',
                $connection,
                Capability::CreateDirectMessage->label(),
            ));
        }

        $user = $recipient instanceof User ? $recipient : new User($recipient);
        $resolved = $driver->openDirectMessage($user->id);
        $threadId = new ThreadId($connection, $resolved->channel, $resolved->thread);

        if ($driver instanceof ConverseFake) {
            $driver->recordDirectMessage($threadId, $user->id);
        }

        return $this->threadFor($threadId, $user, directMessage: true, bot: $bot);
    }

    public function incoming(string $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        Container::getInstance()->make(ConcurrencyManager::class)->dispatch($this->registered($bot), $event);
    }
}
