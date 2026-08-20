<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Traits\Macroable;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ToolBuilder;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;
use LogicException;
use RuntimeException;

class BotRegistrar
{
    use Macroable;

    /**
     * @var array<string, Bot>
     */
    protected array $bots = [];

    protected ?Closure $resolveUsersUsing = null;

    protected ?ConverseFake $fake = null;

    public function __construct(protected ConverseManager $manager) {}

    /**
     * @param  class-string|Closure  ...$handlers
     */
    public function bot(string $name, string|Closure ...$handlers): Bot
    {
        if (isset($this->bots[$name])) {
            if ($handlers !== [] && array_values($handlers) !== $this->bots[$name]->registered) {
                throw new LogicException("Bot [{$name}] has already been registered with a different handler.");
            }

            return $this->bots[$name];
        }

        return $this->bots[$name] = new Bot($name, ...$handlers);
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     * @param  class-string  ...$handlers
     */
    public function agent(string $name, string|Closure $agent, string ...$handlers): Bot
    {
        if (isset($this->bots[$name])) {
            if ([$agent, ...array_values($handlers)] !== $this->bots[$name]->registered) {
                throw new LogicException("Bot [{$name}] has already been registered with a different handler.");
            }

            return $this->bots[$name];
        }

        return $this->bots[$name] = Bot::agent($name, $agent, ...$handlers);
    }

    public function has(string $name): bool
    {
        return isset($this->bots[$name]);
    }

    public function registered(string $name): Bot
    {
        return $this->bots[$name] ?? throw new RuntimeException("Bot [{$name}] is not registered.");
    }

    /**
     * @return array<string, Bot>
     */
    public function bots(): array
    {
        return $this->bots;
    }

    public function connection(string $name): Driver
    {
        return $this->fake ?? $this->manager->instance($name);
    }

    public function connectionFor(string $bot, string $name): Driver
    {
        $connections = $this->registered($bot)->connectionNames();

        if (! in_array($name, $connections, true)) {
            throw new RuntimeException("Bot [{$bot}] is not bound to the [{$name}] connection.");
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

    public function resolveUsersUsing(Closure $resolver): void
    {
        $this->resolveUsersUsing = $resolver;
    }

    public function resolveUser(Author $author, string $connection): ?Authenticatable
    {
        if (! $this->resolveUsersUsing instanceof Closure) {
            return null;
        }

        return ($this->resolveUsersUsing)($author, $connection);
    }

    public function fake(): ConverseFake
    {
        return $this->fake ??= new ConverseFake;
    }

    public function tools(): ToolBuilder
    {
        if (! interface_exists(Tool::class)) {
            throw new RuntimeException('Agent tools require the [laravel/ai] package. Run [composer require laravel/ai] to install it.');
        }

        return new ToolBuilder(Container::getInstance()->make(AgentContext::class));
    }

    public function channelFor(ChannelId $channelId, ?Author $author = null, bool $directMessage = false, ?string $bot = null): Channel
    {
        return new Channel(
            $channelId,
            $this->driverFor($bot, $channelId->connection),
            Container::getInstance()->make(ConversationStore::class),
            $author,
            $directMessage,
            $bot,
        );
    }

    public function threadFor(ThreadId $threadId, ?Author $author = null, bool $directMessage = false, ?string $bot = null, ?string $messageId = null): Thread
    {
        return new Thread(
            $threadId,
            $this->driverFor($bot, $threadId->connection),
            Container::getInstance()->make(ConversationStore::class),
            $author,
            $directMessage,
            $bot,
            $messageId,
        );
    }

    public function sendDirectMessage(string $connection, Author|string $recipient, ?string $bot = null): Thread
    {
        $driver = $this->connection($connection);

        if (! $driver instanceof SupportsDirectMessages) {
            throw new RuntimeException("The [{$connection}] connection does not support direct messages.");
        }

        $author = $recipient instanceof Author ? $recipient : new Author($recipient);
        $resolved = $driver->openDirectMessage($author->id);
        $threadId = new ThreadId($connection, $resolved->channel, $resolved->thread);

        if ($driver instanceof ConverseFake) {
            $driver->recordDirectMessage($threadId, $author->id);
        }

        return $this->threadFor($threadId, $author, directMessage: true, bot: $bot);
    }

    public function incoming(string $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        Container::getInstance()->make(ConcurrencyManager::class)->dispatch(
            $this->registered($bot),
            $this->connectionFor($bot, $event->threadId->connection),
            $event,
        );
    }
}
