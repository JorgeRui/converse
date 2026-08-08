<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Modals\Modal;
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

    protected ?int $debounce = null;

    protected Closure|string|null $fallback = null;

    /** @var array<string, Closure|Modal> */
    protected array $actionModals = [];

    /** @var array<string, Closure|Modal> */
    protected array $commandModals = [];

    /** @var array<string, Closure|string> */
    protected array $onModalSubmit = [];

    /** @var array<string, Closure|string> */
    protected array $onModalClose = [];

    /** @var array<string, Closure|string> */
    protected array $modalValidators = [];

    /** @var array<string, Closure|string> */
    protected array $onOptionsLoad = [];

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

    /** @var array<string, string> */
    protected array $commandDescriptions = [];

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

    public function onCommand(string $command, Closure|string $handler, ?string $description = null): static
    {
        $command = Str::ltrim($command, '/');

        $this->onCommand[$command] = $handler;

        if ($description !== null) {
            $this->commandDescriptions[$command] = $description;
        }

        return $this;
    }

    /** @param string|array<int, string> $actionId */
    public function openModalOnAction(string|array $actionId, Modal|Closure $modal): static
    {
        foreach (Arr::wrap($actionId) as $id) {
            $this->actionModals[$id] = $modal;
        }

        return $this;
    }

    public function openModalOnCommand(string $command, Modal|Closure $modal): static
    {
        $this->commandModals[Str::ltrim($command, '/')] = $modal;

        return $this;
    }

    public function onModalSubmit(string $modalId, Closure|string $handler): static
    {
        $this->onModalSubmit[$modalId] = $handler;

        return $this;
    }

    public function onModalClose(string $modalId, Closure|string $handler): static
    {
        $this->onModalClose[$modalId] = $handler;

        return $this;
    }

    public function validateModal(string $modalId, Closure|string $validator): static
    {
        $this->modalValidators[$modalId] = $validator;

        return $this;
    }

    public function onOptionsLoad(string $inputId, Closure|string $handler, ?string $modalId = null): static
    {
        $this->onOptionsLoad[$this->optionsLoadKey($inputId, $modalId)] = $handler;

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

    /** @return array<int, string> */
    public function commandNames(): array
    {
        return array_keys($this->onCommand);
    }

    /** @return array<string, string> */
    public function commandDescriptions(): array
    {
        return $this->commandDescriptions;
    }

    public function modalFor(Action|Command $trigger): Modal|Closure|null
    {
        return $trigger instanceof Action
            ? ($this->actionModals[$trigger->actionId] ?? null)
            : ($this->commandModals[Str::ltrim($trigger->command, '/')] ?? null);
    }

    public function modalSubmitHandler(string $modalId): Closure|string|null
    {
        return $this->onModalSubmit[$modalId] ?? null;
    }

    public function modalCloseHandler(string $modalId): Closure|string|null
    {
        return $this->onModalClose[$modalId] ?? null;
    }

    public function modalValidator(string $modalId): Closure|string|null
    {
        return $this->modalValidators[$modalId] ?? null;
    }

    public function optionsLoadHandler(string $inputId, ?string $modalId = null): Closure|string|null
    {
        return $this->onOptionsLoad[$this->optionsLoadKey($inputId, $modalId)]
            ?? $this->onOptionsLoad[$this->optionsLoadKey($inputId)]
            ?? null;
    }

    public function fallbackHandler(): Closure|string|null
    {
        return $this->fallback;
    }

    protected function optionsLoadKey(string $inputId, ?string $modalId = null): string
    {
        return json_encode([$modalId, $inputId], JSON_THROW_ON_ERROR);
    }
}
