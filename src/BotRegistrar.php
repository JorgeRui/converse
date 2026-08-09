<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ToolBuilder;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Contracts\SupportsDirectMessages;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Testing\ConverseFake;
use LogicException;
use RuntimeException;

class BotRegistrar
{
    /**
     * @var array<string, Bot>
     */
    protected array $bots = [];

    /**
     * @var array<string, class-string|null>
     */
    protected array $handlers = [];

    protected ?Closure $resolveUsersUsing = null;

    protected ?ConverseFake $fake = null;

    public function __construct(protected ConverseManager $manager) {}

    /**
     * @param  class-string|null  $handler
     */
    public function bot(string $name, ?string $handler = null): Bot
    {
        if (isset($this->bots[$name])) {
            if ($handler !== null && $handler !== $this->handlers[$name]) {
                throw new LogicException("Bot [{$name}] has already been registered with a different handler.");
            }

            return $this->bots[$name];
        }

        $this->handlers[$name] = $handler;

        return $this->bots[$name] = new Bot($name, $handler);
    }

    public function has(string $name): bool
    {
        return isset($this->bots[$name]);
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

    public function connectionFor(string $bot, ?string $name = null): Driver
    {
        $connections = $this->bot($bot)->connectionNames();

        if ($name === null) {
            $name = count($connections) === 1
                ? $connections[0]
                : throw new RuntimeException("Bot [{$bot}] is bound to multiple connections. Specify which one to use.");
        }

        if (! in_array($name, $connections, true)) {
            throw new RuntimeException("Bot [{$bot}] is not bound to the [{$name}] connection.");
        }

        return $this->connection($name);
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
        if ($this->resolveUsersUsing === null) {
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
            throw new RuntimeException('Agent tools require the [laravel/ai] package. Run: composer require laravel/ai');
        }

        return new ToolBuilder(Container::getInstance()->make(AgentContext::class));
    }

    public function thread(string $connection, string $channel, ?string $thread = null): Thread
    {
        return $this->threadFor(new ThreadId($connection, $channel, $thread));
    }

    public function threadFor(ThreadId $threadId, ?Author $author = null, bool $directMessage = false): Thread
    {
        return new Thread(
            $threadId,
            $this->connection($threadId->connection),
            Container::getInstance()->make(ThreadStore::class),
            $author,
            $directMessage,
        );
    }

    public function sendDirectMessage(string $connection, Author|string $recipient): Thread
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

        return $this->threadFor($threadId, $author, directMessage: true);
    }

    public function incoming(string $bot, Message|Action|Reaction|Command $event): void
    {
        Container::getInstance()->make(ConcurrencyManager::class)->dispatch(
            $this->bot($bot),
            $this->connection($event->threadId->connection),
            $event,
        );
    }
}
