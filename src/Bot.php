<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Attributes\Debounce;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use ReflectionClass;
use RuntimeException;

class Bot
{
    /**
     * @var array<int, string>
     */
    protected array $connections = [];

    /** @var array{class-string, string}|null */
    protected ?array $onMention = null;

    /** @var array{class-string, string}|null */
    protected ?array $onDirectMessage = null;

    /** @var array{class-string, string}|null */
    protected ?array $onSubscribedMessage = null;

    /** @var class-string<Agent>|Closure|null */
    protected Closure|string|null $agent = null;

    protected bool $subscribeToMentions = true;

    protected ?int $debounce = null;

    /** @var array{class-string, string}|null */
    protected ?array $fallback = null;

    /** @var array<class-string, array{class-string, string}> */
    protected array $catchAll = [];

    /**
     * @param  class-string|null  $handler
     */
    public function __construct(public string $name, ?string $handler = null)
    {
        if ($handler === null) {
            return;
        }

        $this->registerHandler($handler);

        $attribute = (new ReflectionClass($handler))->getAttributes(Debounce::class)[0] ?? null;

        if ($attribute !== null) {
            $this->debounce($attribute->newInstance()->milliseconds);
        }
    }

    /**
     * @param  string|array<int, string>  $connections
     */
    public function connection(string|array $connections, string ...$additionalConnections): static
    {
        $this->connections = collect([...$this->connections, ...Arr::wrap($connections), ...$additionalConnections])
            ->unique()
            ->values()
            ->all();

        return $this;
    }

    /**
     * @param  class-string  $event
     * @return array{class-string, string}|null
     */
    public function catchAllHandler(string $event): ?array
    {
        return $this->catchAll[$event] ?? null;
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    public function agent(string|Closure $agent, bool $subscribe = true): static
    {
        if (! interface_exists(Agent::class)) {
            throw new RuntimeException('Attaching an agent requires the [laravel/ai] package. Run: composer require laravel/ai');
        }

        $this->agent = $agent;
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

    /** @return array{class-string, string}|null */
    public function mentionHandler(): ?array
    {
        return $this->onMention;
    }

    /** @return array{class-string, string}|null */
    public function directMessageHandler(): ?array
    {
        return $this->onDirectMessage;
    }

    /** @return array{class-string, string}|null */
    public function subscribedMessageHandler(): ?array
    {
        return $this->onSubscribedMessage;
    }

    /** @return array{class-string, string}|null */
    public function fallbackHandler(): ?array
    {
        return $this->fallback;
    }

    /**
     * @param  class-string  $handler
     */
    protected function registerHandler(string $handler): void
    {
        $dedicated = [
            HandlesMentions::class => ['onMention', 'handleMention'],
            HandlesDirectMessages::class => ['onDirectMessage', 'handleDirectMessage'],
            HandlesSubscribedMessages::class => ['onSubscribedMessage', 'handleSubscribedMessage'],
            HandlesFallback::class => ['fallback', 'handleFallback'],
        ];

        foreach ($dedicated as $contract => [$property, $method]) {
            if (is_subclass_of($handler, $contract)) {
                $this->{$property} = [$handler, $method];
            }
        }

        $catchAll = [
            HandlesMessages::class => [Message::class => 'handleMessage'],
            HandlesActions::class => [Action::class => 'handleAction'],
            HandlesReactions::class => [Reaction::class => 'handleReaction'],
            HandlesCommands::class => [Command::class => 'handleCommand'],
        ];

        foreach ($catchAll as $contract => $events) {
            if (! is_subclass_of($handler, $contract)) {
                continue;
            }

            foreach ($events as $event => $method) {
                $this->catchAll[$event] = [$handler, $method];
            }
        }
    }
}
