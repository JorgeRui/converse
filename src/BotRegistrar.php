<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ToolBuilder;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\State\ConversationStore;
use Laravel\Converse\Testing\ConverseFake;
use RuntimeException;

class BotRegistrar
{
    /**
     * @var array<string, Bot>
     */
    protected array $bots = [];

    protected ?Closure $identifyUsing = null;

    protected ?ConverseFake $fake = null;

    public function __construct(protected ConverseManager $manager) {}

    public function bot(string $name): Bot
    {
        return $this->bots[$name] ??= new Bot($name);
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

    public function connectionHandling(string $bot, Request $request): Driver
    {
        $connections = collect($this->bot($bot)->connectionNames())->map($this->connection(...));

        if (count($connections) === 1) {
            return $connections->first();
        }

        return $connections->first(fn (Driver $connection): bool => $connection->handles($request))
            ?? throw new RuntimeException("Unable to determine which connection of bot [{$bot}] received the request.");
    }

    public function extend(string $driver, Closure $callback): void
    {
        $this->manager->extend($driver, $callback);
    }

    public function identifyUsing(Closure $resolver): void
    {
        $this->identifyUsing = $resolver;
    }

    public function resolveUser(Author $author, string $driver): ?Authenticatable
    {
        if ($this->identifyUsing === null) {
            return null;
        }

        return ($this->identifyUsing)($author, $driver);
    }

    public function fake(): ConverseFake
    {
        return $this->fake ??= new ConverseFake;
    }

    public function tools(): ToolBuilder
    {
        return new ToolBuilder(Container::getInstance()->make(AgentContext::class));
    }

    public function incoming(string $bot, Message|Action|Reaction|Command $event): void
    {
        $container = Container::getInstance();

        $conversation = new Conversation(
            $event->key,
            $this->connection($event->key->connection),
            $container->make(ConversationStore::class),
            $event->author,
        );

        $container->make(EventRouter::class)->route($this->bot($bot), $event, $conversation);
    }
}
