<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class Thread
{
    use Macroable;

    public function __construct(
        public ThreadId $threadId,
        protected Driver $driver,
        protected ConversationStore $conversations,
        public ?User $user = null,
        protected bool $directMessage = false,
        protected ?string $bot = null,
        protected ?string $messageId = null,
    ) {}

    public function connection(): string
    {
        return $this->threadId->connection;
    }

    public function bot(): ?string
    {
        return $this->bot;
    }

    public function platform(): string
    {
        return $this->driver->platform();
    }

    public function isDirectMessage(): bool
    {
        return $this->directMessage;
    }

    public function supports(Capability $capability): bool
    {
        return $capability->supportedBy($this->driver);
    }

    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver
     */
    protected function driverFor(string $contract, Capability ...$capabilities): Driver
    {
        if (! $this->driver instanceof $contract) {
            throw $this->unsupported(...$capabilities);
        }

        return $this->driver;
    }

    protected function unsupported(Capability ...$capabilities): UnsupportedCapabilityException
    {
        return new UnsupportedCapabilityException(sprintf(
            'The [%s] connection does not support %s.',
            $this->threadId->connection,
            collect($capabilities)->map->label()->implode(' or '),
        ));
    }

    public function send(Card|Markdown|string $content): SentMessage
    {
        return $this->deliver($this->threadId, $content);
    }

    public function ask(string $prompt, ?string $as = null): void
    {
        $bot = $this->bot ?? throw new InvalidBotException('Unable to ask a thread that is not bound to a bot.');

        $registrar = app(BotRegistrar::class);

        if (! $registrar->registered($bot)->isAgentBot()) {
            throw new InvalidBotException("Bot [{$bot}] has no agent, so it cannot be asked. Define the bot with [Converse::agent()].");
        }

        $registrar->incoming($bot, new Message(
            threadId: $this->threadId,
            text: $prompt,
            user: new User(''),
            sentAt: Date::now()->toDateTimeImmutable(),
            isDirectMessage: $this->directMessage,
            isScheduled: true,
            id: $as === null ? null : "schedule:{$bot}:{$as}",
        ));
    }

    protected function deliver(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return $this->record($this->scoped(fn (): SentMessage => $this->driver->send($threadId, $content)), $content);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function scoped(Closure $callback): mixed
    {
        return app(ThreadContext::class)->for($this, $callback);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<int, Attachment>  $attachments
     */
    protected function record(SentMessage $sent, Card|Markdown|string $content, array $meta = [], array $attachments = []): SentMessage
    {
        $this->conversations->storeBotMessage($this->bot, $sent, $this->textFor($content), $meta, $attachments);

        return $sent;
    }

    public function sendAttachment(Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $sent = $this->scoped(fn (): SentMessage => $this->driverFor(SupportsCreateAttachments::class, Capability::CreateAttachment)
            ->sendAttachment($this->threadId, $attachment, $caption));

        return $this->record($sent, $caption ?? $attachment->label(), [], [$attachment]);
    }

    protected function textFor(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? $content->fallbackText() : (string) $content;
    }

    public function sendEphemeral(Card|Markdown|string $content): SentMessage
    {
        if ($this->user instanceof User && $this->driver instanceof SupportsCreateEphemeralMessages) {
            $driver = $this->driver;
            $user = $this->user;

            return $this->scoped(fn (): SentMessage => $driver->sendEphemeral($this->threadId, $content, $user));
        }

        if ($this->directMessage) {
            return $this->send($content);
        }

        if (! $this->user instanceof User) {
            throw new UnsupportedCapabilityException('Unable to send an ephemeral message without a recipient.');
        }

        $directMessage = $this
            ->driverFor(SupportsCreateDirectMessages::class, Capability::CreateEphemeralMessage, Capability::CreateDirectMessage)
            ->openDirectMessage($this->user->id);

        return $this->record($this->scoped(fn (): SentMessage => $this->driver->send(
            new ThreadId($this->threadId->connection, $directMessage->channel, $directMessage->thread),
            $content,
        )), $content);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $edited = $this->scoped(fn (): SentMessage => $this->driverFor(SupportsUpdateMessages::class, Capability::UpdateMessage)
            ->edit($message, $content));

        $this->conversations->updateBotMessage($this->bot, $message, $this->textFor($content));

        return $edited;
    }

    public function delete(SentMessage $message): void
    {
        $this->driverFor(SupportsDeleteMessages::class, Capability::DeleteMessage)->delete($message);

        $this->conversations->deleteBotMessage($this->bot, $message);
    }

    public function hasSent(string $messageId): bool
    {
        return $this->conversations->isBotMessage($this->threadId, $messageId, $this->bot);
    }

    public function subscribe(): void
    {
        $this->conversations->subscribe($this->threadId, $this->bot);
    }

    public function unsubscribe(): void
    {
        $this->conversations->unsubscribe($this->threadId, $this->bot);
    }

    public function isSubscribed(): bool
    {
        return $this->conversations->isSubscribed($this->threadId, $this->bot);
    }

    public function startedByBot(): bool
    {
        return $this->bot !== null && $this->conversations->startedThread($this->bot, $this->threadId);
    }

    public function meta(?string $name = null, mixed $default = null): mixed
    {
        return Arr::get($this->conversations->meta($this->threadId, $this->bot), $name, $default);
    }

    public function putMeta(string $name, mixed $value): void
    {
        $this->conversations->putMeta($this->threadId, $name, $value, $this->bot);
    }

    public function forgetMeta(string $name): void
    {
        $this->conversations->forgetMeta($this->threadId, $name, $this->bot);
    }

    public function typing(?string $status = null): void
    {
        if (! $this->driver instanceof SupportsUpdateStatuses) {
            return;
        }

        $driver = $this->driver;

        rescue(function () use ($driver, $status): void {
            $driver->typing($this->threadId, $this->messageId, $status);
        });
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor(SupportsCreateReactions::class, Capability::CreateReaction)->react($message, $emoji);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor(SupportsDeleteReactions::class, Capability::DeleteReaction)->removeReaction($message, $emoji);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? SupportsListMessages::MAX_MESSAGES : max(1, min($limit, SupportsListMessages::MAX_MESSAGES));

        if (! $this->driver instanceof SupportsListMessages) {
            return $this->conversations->messages($this->threadId, $this->bot, $limit, $cursor);
        }

        $driver = $this->driver;

        return LazyCollection::make(function () use ($driver, $limit, $cursor): Generator {
            $delivered = false;

            foreach ($driver->messages($this->threadId, $limit, $cursor) as $message) {
                $delivered = true;

                yield $message;
            }

            if (! $delivered) {
                yield from $this->conversations->messages($this->threadId, $this->bot, $limit, $cursor);
            }
        })->remember()->take($limit);
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(?int $limit = null): array
    {
        return collect($this->conversations->messages($this->threadId, $this->bot, $limit ?? SupportsListMessages::MAX_MESSAGES))
            ->flatMap(fn (Message $message): array => $message->attachments)
            ->filter(fn (Attachment $attachment): bool => $attachment->isStored())
            ->unique(fn (Attachment $attachment): string => (string) $attachment->path)
            ->values()
            ->all();
    }

    /**
     * @return array<int, User>
     */
    public function users(): array
    {
        return collect($this->messages())
            ->reject(fn (Message $message): bool => $message->user->isBot || $message->user->id === '')
            ->map(fn (Message $message): User => $message->user)
            ->unique(fn (User $user): string => $user->id)
            ->values()
            ->all();
    }

    public function channel(): Channel
    {
        return new Channel(
            $this->threadId->channelId(),
            $this->driver,
            $this->conversations,
            $this->user,
            $this->directMessage,
            $this->bot,
        );
    }

    public function mention(User|string $user): string
    {
        return $this->driver->mention($user);
    }

    public function userInfo(User|string $user): ?User
    {
        $id = $user instanceof User ? $user->id : $user;

        if ($id === '' || ! $this->driver instanceof SupportsGetUsers) {
            return null;
        }

        return $this->driver->userInfo($id);
    }
}
