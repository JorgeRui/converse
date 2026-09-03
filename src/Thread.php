<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use Laravel\Converse\Actions\CreateAttachmentAction;
use Laravel\Converse\Actions\CreateEphemeralMessageAction;
use Laravel\Converse\Actions\CreateIncomingMessageAction;
use Laravel\Converse\Actions\CreateMessageAction;
use Laravel\Converse\Actions\CreateReactionAction;
use Laravel\Converse\Actions\CreateSubscriptionAction;
use Laravel\Converse\Actions\DeleteMessageAction;
use Laravel\Converse\Actions\DeleteReactionAction;
use Laravel\Converse\Actions\DeleteSubscriptionAction;
use Laravel\Converse\Actions\GetUserAction;
use Laravel\Converse\Actions\ListAttachmentsAction;
use Laravel\Converse\Actions\ListMessagesAction;
use Laravel\Converse\Actions\ListUsersAction;
use Laravel\Converse\Actions\UpdateMessageAction;
use Laravel\Converse\Actions\UpdateStatusAction;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class Thread
{
    public function __construct(
        protected ThreadId $threadId,
        protected Driver $driver,
        protected ConversationStore $conversations,
        protected ?User $user = null,
        protected bool $directMessage = false,
        protected ?string $bot = null,
        protected ?string $messageId = null,
    ) {}

    public function threadId(): ThreadId
    {
        return $this->threadId;
    }

    public function driver(): Driver
    {
        return $this->driver;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function messageId(): ?string
    {
        return $this->messageId;
    }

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

    public function send(Card|Markdown|string $content): SentMessage
    {
        return Container::getInstance()->make(CreateMessageAction::class)->handle($this, $content);
    }

    public function ask(string $prompt, ?string $as = null): void
    {
        Container::getInstance()->make(CreateIncomingMessageAction::class)->handle($this, $prompt, $as);
    }

    public function sendAttachment(Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        return Container::getInstance()->make(CreateAttachmentAction::class)->handle($this, $attachment, $caption);
    }

    public function sendEphemeral(Card|Markdown|string $content): SentMessage
    {
        return Container::getInstance()->make(CreateEphemeralMessageAction::class)->handle($this, $content);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return Container::getInstance()->make(UpdateMessageAction::class)->handle($this, $message, $content);
    }

    public function delete(SentMessage $message): void
    {
        Container::getInstance()->make(DeleteMessageAction::class)->handle($this, $message);
    }

    public function hasSent(string $messageId): bool
    {
        return $this->conversations->isBotMessage($this->threadId, $messageId, $this->bot);
    }

    public function subscribe(): void
    {
        Container::getInstance()->make(CreateSubscriptionAction::class)->handle($this);
    }

    public function unsubscribe(): void
    {
        Container::getInstance()->make(DeleteSubscriptionAction::class)->handle($this);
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
        Container::getInstance()->make(UpdateStatusAction::class)->handle($this, $status);
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        Container::getInstance()->make(CreateReactionAction::class)->handle($this, $message, $emoji);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        Container::getInstance()->make(DeleteReactionAction::class)->handle($this, $message, $emoji);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(?int $limit = null, ?string $cursor = null): iterable
    {
        return Container::getInstance()->make(ListMessagesAction::class)->handle($this, $limit, $cursor);
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(?int $limit = null): array
    {
        return Container::getInstance()->make(ListAttachmentsAction::class)->handle($this, $limit);
    }

    /**
     * @return array<int, User>
     */
    public function users(): array
    {
        return Container::getInstance()->make(ListUsersAction::class)->handle($this);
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
        return Container::getInstance()->make(GetUserAction::class)->handle($this, $user);
    }
}
