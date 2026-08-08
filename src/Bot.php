<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use RuntimeException;

class Bot
{
    /**
     * @var array<int, string>
     */
    protected array $connections = [];

    protected Closure|string|null $onMention = null;

    protected Closure|string|null $onDirectMessage = null;

    protected Closure|string|null $onSubscribedMessage = null;

    /** @var class-string<Agent>|Closure|null */
    protected Closure|string|null $agent = null;

    protected bool $subscribeToMentions = true;

    /**
     * @var array{strategy: string, debounce?: int}|null
     */
    protected ?array $concurrency = null;

    protected Closure|string|null $fallback = null;

    /**
     * @var array<string, Closure|string>
     */
    protected array $onMessage = [];

    /**
     * @var array<string, Closure|string>
     */
    protected array $onAction = [];

    /**
     * @var array<string, Closure|string>
     */
    protected array $onReaction = [];

    /**
     * @var array<string, Closure|string>
     */
    protected array $onCommand = [];

    public function __construct(public string $name) {}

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

    /**
     * @param  string|array<string, mixed>  $concurrency
     */
    public function concurrency(string|array $concurrency): static
    {
        $options = is_string($concurrency) ? ['strategy' => $concurrency] : $concurrency;
        $strategy = $options['strategy'] ?? null;

        if (! is_string($strategy)) {
            throw new InvalidArgumentException('Concurrency strategy must be [queue] or [burst].');
        }

        if (! in_array($strategy, ['queue', 'burst'], true)) {
            throw new InvalidArgumentException("Unsupported concurrency strategy [{$strategy}].");
        }

        if (isset($options['debounce']) && (! is_int($options['debounce']) || $options['debounce'] < 0)) {
            throw new InvalidArgumentException('Concurrency debounce must be a non-negative integer.');
        }

        $this->concurrency = ['strategy' => $strategy];

        if (isset($options['debounce'])) {
            $this->concurrency['debounce'] = $options['debounce'];
        }

        return $this;
    }

    /**
     * @return array{strategy: string, debounce: int, lock_seconds: int, wait_seconds: int}
     */
    public function concurrencyOptions(): array
    {
        $defaults = (array) config('converse.processing.concurrency');
        $options = [...$defaults, ...($this->concurrency ?? [])];
        $strategy = $options['strategy'] ?? 'queue';
        $debounce = $this->concurrency['debounce'] ?? (int) ($defaults['debounce'] ?? 1500);

        if (! is_string($strategy) || ! in_array($strategy, ['queue', 'burst'], true)) {
            throw new InvalidArgumentException('The configured concurrency strategy must be [queue] or [burst].');
        }

        if ($debounce < 0) {
            throw new InvalidArgumentException('Concurrency debounce must be a non-negative integer.');
        }

        return [
            'strategy' => $strategy,
            'debounce' => $debounce,
            'lock_seconds' => (int) ($options['lock_seconds'] ?? 90),
            'wait_seconds' => (int) ($options['wait_seconds'] ?? 60),
        ];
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

    public function onMention(Closure|string $handler): static
    {
        $this->onMention = $handler;

        return $this;
    }

    public function onDirectMessage(Closure|string $handler): static
    {
        $this->onDirectMessage = $handler;

        return $this;
    }

    public function onSubscribedMessage(Closure|string $handler): static
    {
        $this->onSubscribedMessage = $handler;

        return $this;
    }

    public function onMessage(string $pattern, Closure|string $handler): static
    {
        $this->onMessage[$pattern] = $handler;

        return $this;
    }

    /**
     * @param  string|array<int, string>  $actionId
     */
    public function onAction(string|array $actionId, Closure|string $handler): static
    {
        foreach (Arr::wrap($actionId) as $id) {
            $this->onAction[$id] = $handler;
        }

        return $this;
    }

    /**
     * @param  Emoji|string|array<int, Emoji|string>  $emoji
     */
    public function onReaction(Emoji|string|array $emoji, Closure|string $handler): static
    {
        foreach (Arr::wrap($emoji) as $name) {
            $this->onReaction[Emoji::unicode($name)] = $handler;
        }

        return $this;
    }

    public function onCommand(string $command, Closure|string $handler): static
    {
        $this->onCommand[Str::ltrim($command, '/')] = $handler;

        return $this;
    }

    public function fallback(Closure|string $handler): static
    {
        $this->fallback = $handler;

        return $this;
    }

    public function mentionHandler(): Closure|string|null
    {
        return $this->onMention;
    }

    public function directMessageHandler(): Closure|string|null
    {
        return $this->onDirectMessage;
    }

    public function subscribedMessageHandler(): Closure|string|null
    {
        return $this->onSubscribedMessage;
    }

    /**
     * @return array<string, Closure|string>
     */
    public function messageHandlers(): array
    {
        return $this->onMessage;
    }

    public function actionHandler(string $actionId): Closure|string|null
    {
        return $this->onAction[$actionId] ?? null;
    }

    public function reactionHandler(Emoji|string $emoji): Closure|string|null
    {
        return $this->onReaction[Emoji::unicode($emoji)] ?? null;
    }

    public function commandHandler(string $command): Closure|string|null
    {
        return $this->onCommand[Str::ltrim($command, '/')] ?? null;
    }

    public function fallbackHandler(): Closure|string|null
    {
        return $this->fallback;
    }
}
