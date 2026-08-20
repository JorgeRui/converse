<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Attributes\Debounce;
use Laravel\Converse\Attributes\StoresAttachments;
use Laravel\Converse\Attributes\SubscribesToMentions;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesEvents;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessageDeletions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesMessageUpdates;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use LogicException;
use ReflectionClass;
use RuntimeException;

class Bot
{
    /**
     * @var array<int, string>
     */
    protected array $connections = [];

    /** @var array<string, array{class-string, string}> */
    protected array $handlers = [];

    /** @var class-string<Agent>|Closure|null */
    protected Closure|string|null $agent = null;

    /** @var array<int, class-string|Closure> */
    public array $registered;

    protected bool $subscribeToMentions = false;

    protected bool $agentFirst = false;

    protected ?bool $storeAttachments = null;

    protected ?string $attachmentDisk = null;

    protected ?int $debounce = null;

    /**
     * @param  class-string|Closure  ...$handlers
     */
    public function __construct(public string $name, string|Closure ...$handlers)
    {
        $this->registered = array_values($handlers);

        foreach ($handlers as $handler) {
            if ($handler instanceof Closure || is_subclass_of($handler, Agent::class)) {
                throw new LogicException("Bot [{$name}] may not register an agent. Use Converse::agent() to define an agent-driven bot.");
            }

            $this->register($handler);
        }
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     * @param  class-string  ...$handlers
     */
    public static function agent(string $name, Closure|string $agent, string ...$handlers): self
    {
        $bot = new self($name);

        $bot->agentFirst = true;
        $bot->registered = [$agent, ...array_values($handlers)];
        $bot->registerAgent($agent);

        foreach ($handlers as $handler) {
            $bot->register($handler);
        }

        return $bot;
    }

    public function isAgentBot(): bool
    {
        return $this->agentFirst;
    }

    /**
     * @param  class-string  $handler
     */
    protected function register(string $handler): void
    {
        $this->registerHandler($handler);

        $reflection = new ReflectionClass($handler);

        $this->applyDebounce($reflection);
        $this->applyAttachments($reflection);

        if ($this->attribute($reflection, SubscribesToMentions::class) instanceof SubscribesToMentions) {
            $this->subscribeMentions();
        }
    }

    /**
     * @param  ReflectionClass<object>  $handler
     */
    protected function applyDebounce(ReflectionClass $handler): void
    {
        $attribute = $this->attribute($handler, Debounce::class);

        if (! $attribute instanceof Debounce) {
            return;
        }

        if ($this->debounce !== null && $this->debounce !== $attribute->milliseconds) {
            throw new LogicException("Bot [{$this->name}] has conflicting debounce attributes.");
        }

        $this->debounce($attribute->milliseconds);
    }

    /**
     * @param  ReflectionClass<object>  $handler
     */
    protected function applyAttachments(ReflectionClass $handler): void
    {
        $attribute = $this->attribute($handler, StoresAttachments::class);

        if (! $attribute instanceof StoresAttachments) {
            return;
        }

        if ($this->storeAttachments === true && $this->attachmentDisk !== $attribute->disk) {
            throw new LogicException("Bot [{$this->name}] has conflicting attachment attributes.");
        }

        $this->storeAttachments($attribute->disk);
    }

    /**
     * @template TAttribute of object
     *
     * @param  ReflectionClass<object>  $handler
     * @param  class-string<TAttribute>  $attribute
     * @return TAttribute|null
     */
    protected function attribute(ReflectionClass $handler, string $attribute): ?object
    {
        return ($handler->getAttributes($attribute)[0] ?? null)?->newInstance();
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    protected function registerAgent(string|Closure $agent): void
    {
        if (! interface_exists(Agent::class)) {
            throw new RuntimeException('Attaching an agent requires the [laravel/ai] package. Run: composer require laravel/ai');
        }

        $this->agent = $agent;
    }

    /**
     * @param  string|array<int, string>  $connections
     */
    public function connection(string|array $connections, string ...$additionalConnections): static
    {
        $this->connections = array_values(array_unique([
            ...$this->connections,
            ...Arr::wrap($connections),
            ...$additionalConnections,
        ]));

        return $this;
    }

    public function subscribeMentions(bool $subscribe = true): static
    {
        $this->subscribeToMentions = $subscribe;

        return $this;
    }

    /**
     * @return class-string<Agent>|Closure|null
     */
    public function agentResolver(): string|Closure|null
    {
        return $this->agent;
    }

    public function subscribesToMentions(): bool
    {
        return $this->subscribeToMentions;
    }

    public function storeAttachments(?string $disk = null): static
    {
        $this->storeAttachments = true;
        $this->attachmentDisk = $disk;

        return $this;
    }

    public function storesAttachments(): bool
    {
        return $this->storeAttachments ?? $this->configuredDisk() !== null;
    }

    public function attachmentDisk(): ?string
    {
        return $this->attachmentDisk ?? $this->configuredDisk();
    }

    protected function configuredDisk(): ?string
    {
        $disk = config('converse.attachments.disk');

        return is_string($disk) ? $disk : null;
    }

    public function debounce(int $milliseconds): static
    {
        if ($milliseconds < 0) {
            throw new InvalidArgumentException('Concurrency debounce must be a non-negative integer.');
        }

        $this->debounce = $milliseconds;

        return $this;
    }

    public function debounceMilliseconds(): int
    {
        return $this->debounce ?? (int) config('converse.processing.concurrency.debounce');
    }

    /**
     * @return array<int, string>
     */
    public function connectionNames(): array
    {
        return $this->connections !== []
            ? $this->connections
            : throw new RuntimeException("Bot [{$this->name}] has no connection. Call connection() when defining the bot.");
    }

    public function channel(string $connection, string $channel): Channel
    {
        return $this->registrar()->channelFor(new ChannelId($connection, $channel), bot: $this->name);
    }

    public function thread(string $connection, string $channel, ?string $thread = null): Thread
    {
        return $this->registrar()->threadFor(new ThreadId($connection, $channel, $thread), bot: $this->name);
    }

    public function sendDirectMessage(string $connection, Author|string $recipient): Thread
    {
        $this->registrar()->connectionFor($this->name, $connection);

        return $this->registrar()->sendDirectMessage($connection, $recipient, $this->name);
    }

    protected function registrar(): BotRegistrar
    {
        return Container::getInstance()->make(BotRegistrar::class);
    }

    /**
     * @return array{class-string, string}|null
     */
    public function handlerFor(RoutingSlot|string $slot): ?array
    {
        return $this->handlers[$slot instanceof RoutingSlot ? $slot->value : $slot] ?? null;
    }

    /**
     * @param  class-string  $handler
     */
    protected function registerHandler(string $handler): void
    {
        $contracts = [
            HandlesMentions::class => [RoutingSlot::Mention->value, 'handleMention'],
            HandlesDirectMessages::class => [RoutingSlot::DirectMessage->value, 'handleDirectMessage'],
            HandlesSubscribedMessages::class => [RoutingSlot::SubscribedMessage->value, 'handleSubscribedMessage'],
            HandlesFallback::class => [RoutingSlot::Fallback->value, 'handleFallback'],
            HandlesEvents::class => [RoutingSlot::Event->value, 'handle'],
            HandlesMessages::class => [Message::class, 'handleMessage'],
            HandlesMessageUpdates::class => [MessageUpdated::class, 'handleMessageUpdate'],
            HandlesMessageDeletions::class => [MessageDeleted::class, 'handleMessageDeleted'],
            HandlesActions::class => [Action::class, 'handleAction'],
            HandlesReactions::class => [Reaction::class, 'handleReaction'],
            HandlesCommands::class => [Command::class, 'handleCommand'],
        ];

        foreach ($contracts as $contract => [$slot, $method]) {
            if (is_subclass_of($handler, $contract)) {
                if (isset($this->handlers[$slot])) {
                    throw new LogicException("Bot [{$this->name}] has multiple handlers for routing slot [{$slot}].");
                }

                $this->handlers[$slot] = [$handler, $method];
            }
        }
    }
}
