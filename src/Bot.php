<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesModals;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Modals\Modal;
use RuntimeException;

class Bot
{
    /**
     * @var array<int, string>
     */
    protected array $connections = [];

    /** @var Closure|string|array<int, string>|null */
    protected Closure|string|array|null $onMention = null;

    /** @var Closure|string|array<int, string>|null */
    protected Closure|string|array|null $onDirectMessage = null;

    /** @var Closure|string|array<int, string>|null */
    protected Closure|string|array|null $onSubscribedMessage = null;

    /** @var class-string<Agent>|Closure|null */
    protected Closure|string|null $agent = null;

    protected bool $subscribeToMentions = true;

    protected ?int $debounce = null;

    /** @var Closure|string|array<int, string>|null */
    protected Closure|string|array|null $fallback = null;

    /** @var array<class-string, array<int, string>> */
    protected array $catchAll = [];

    /** @var array<string, Closure|Modal> */
    protected array $actionModals = [];

    /** @var array<string, Closure|Modal> */
    protected array $commandModals = [];

    /** @var array<string, Closure|string|array<int, string>> */
    protected array $onModalSubmit = [];

    /** @var array<string, Closure|string|array<int, string>> */
    protected array $onModalClose = [];

    /** @var array<string, Closure|string|array<int, string>> */
    protected array $modalValidators = [];

    /** @var array<string, Closure|string|array<int, string>> */
    protected array $onOptionsLoad = [];

    /**
     * @var array<string, Closure|string|array<int, string>>
     */
    protected array $onMessage = [];

    /**
     * @var array<string, Closure|string|array<int, string>>
     */
    protected array $onAction = [];

    /**
     * @var array<string, Closure|string|array<int, string>>
     */
    protected array $onReaction = [];

    /**
     * @var array<string, Closure|string|array<int, string>>
     */
    protected array $onCommand = [];

    /** @var array<string, string> */
    protected array $commandDescriptions = [];

    protected ?BotEvent $event = null;

    public function __construct(public string $name) {}

    public function forEvent(BotEvent $event): static
    {
        $bot = clone $this;
        $bot->event = $event;

        return $bot;
    }

    public function user(): ?Authenticatable
    {
        return $this->event?->user();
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
     * @param  class-string  $handler
     */
    public function handledBy(string $handler): static
    {
        $dedicated = [
            HandlesMentions::class => ['onMention', 'handleMention'],
            HandlesDirectMessages::class => ['onDirectMessage', 'handleDirectMessage'],
            HandlesSubscribedMessages::class => ['onSubscribedMessage', 'handleSubscribedMessage'],
            HandlesFallback::class => ['fallback', 'handleFallback'],
        ];

        foreach ($dedicated as $contract => [$register, $method]) {
            if (is_subclass_of($handler, $contract)) {
                $this->{$register}([$handler, $method]);
            }
        }

        $catchAll = [
            HandlesMessages::class => [Message::class => 'handleMessage'],
            HandlesActions::class => [Action::class => 'handleAction'],
            HandlesReactions::class => [Reaction::class => 'handleReaction'],
            HandlesCommands::class => [Command::class => 'handleCommand'],
            HandlesModals::class => [
                ModalSubmission::class => 'handleModalSubmit',
                ModalClosed::class => 'handleModalClose',
            ],
        ];

        foreach ($catchAll as $contract => $events) {
            if (! is_subclass_of($handler, $contract)) {
                continue;
            }

            foreach ($events as $event => $method) {
                $this->catchAll[$event] = [$handler, $method];
            }
        }

        return $this;
    }

    /**
     * @param  class-string  $event
     * @return array<int, string>|null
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

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onMention(Closure|string|array $handler): static
    {
        $this->onMention = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onDirectMessage(Closure|string|array $handler): static
    {
        $this->onDirectMessage = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onSubscribedMessage(Closure|string|array $handler): static
    {
        $this->onSubscribedMessage = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onMessage(string $pattern, Closure|string|array $handler): static
    {
        $this->onMessage[$pattern] = $handler;

        return $this;
    }

    /**
     * @param  string|array<int, string>  $actionId
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onAction(string|array $actionId, Closure|string|array $handler): static
    {
        foreach (Arr::wrap($actionId) as $id) {
            $this->onAction[$id] = $handler;
        }

        return $this;
    }

    /**
     * @param  Emoji|string|array<int, Emoji|string>  $emoji
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onReaction(Emoji|string|array $emoji, Closure|string|array $handler): static
    {
        foreach (Arr::wrap($emoji) as $name) {
            $this->onReaction[Emoji::unicode($name)] = $handler;
        }

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onCommand(string $command, Closure|string|array $handler, ?string $description = null): static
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

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onModalSubmit(string $modalId, Closure|string|array $handler): static
    {
        $this->onModalSubmit[$modalId] = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onModalClose(string $modalId, Closure|string|array $handler): static
    {
        $this->onModalClose[$modalId] = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $validator
     */
    public function validateModal(string $modalId, Closure|string|array $validator): static
    {
        $this->modalValidators[$modalId] = $validator;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function onOptionsLoad(string $inputId, Closure|string|array $handler, ?string $modalId = null): static
    {
        $this->onOptionsLoad[$this->optionsLoadKey($inputId, $modalId)] = $handler;

        return $this;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     */
    public function fallback(Closure|string|array $handler): static
    {
        $this->fallback = $handler;

        return $this;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function mentionHandler(): Closure|string|array|null
    {
        return $this->onMention;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function directMessageHandler(): Closure|string|array|null
    {
        return $this->onDirectMessage;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function subscribedMessageHandler(): Closure|string|array|null
    {
        return $this->onSubscribedMessage;
    }

    /**
     * @return array<string, Closure|string|array<int, string>>
     */
    public function messageHandlers(): array
    {
        return $this->onMessage;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function actionHandler(string $actionId): Closure|string|array|null
    {
        return $this->onAction[$actionId] ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function reactionHandler(Emoji|string $emoji): Closure|string|array|null
    {
        return $this->onReaction[Emoji::unicode($emoji)] ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function commandHandler(string $command): Closure|string|array|null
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

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function modalSubmitHandler(string $modalId): Closure|string|array|null
    {
        return $this->onModalSubmit[$modalId] ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function modalCloseHandler(string $modalId): Closure|string|array|null
    {
        return $this->onModalClose[$modalId] ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function modalValidator(string $modalId): Closure|string|array|null
    {
        return $this->modalValidators[$modalId] ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function optionsLoadHandler(string $inputId, ?string $modalId = null): Closure|string|array|null
    {
        return $this->onOptionsLoad[$this->optionsLoadKey($inputId, $modalId)]
            ?? $this->onOptionsLoad[$this->optionsLoadKey($inputId)]
            ?? null;
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    public function fallbackHandler(): Closure|string|array|null
    {
        return $this->fallback;
    }

    protected function optionsLoadKey(string $inputId, ?string $modalId = null): string
    {
        return json_encode([$modalId, $inputId], JSON_THROW_ON_ERROR);
    }
}
