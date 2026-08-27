<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ChannelInfo;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\User;

class Channel
{
    use Macroable;

    public function __construct(
        public ChannelId $channelId,
        protected Driver $driver,
        protected ConversationStore $conversations,
        public ?User $user = null,
        protected bool $directMessage = false,
        protected ?string $bot = null,
    ) {}

    public function connection(): string
    {
        return $this->channelId->connection;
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

    public function thread(string $thread): Thread
    {
        return $this->threadFor($thread);
    }

    public function send(Card|Markdown|string $content): SentMessage
    {
        return $this->threadFor()->send($content);
    }

    public function sendEphemeral(Card|Markdown|string $content, User|string $recipient): SentMessage
    {
        return $this->threadFor(user: $recipient instanceof User ? $recipient : new User($recipient))
            ->sendEphemeral($content);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return $this->threadFor()->messages();
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(): iterable
    {
        return $this->threadFor()->allMessages();
    }

    public function info(): ?ChannelInfo
    {
        return $this->driver instanceof SupportsChannelInfo
            ? $this->driver->channelInfo($this->channelId)
            : null;
    }

    public function meta(?string $name = null, mixed $default = null): mixed
    {
        return $this->threadFor()->meta($name, $default);
    }

    public function putMeta(string $name, mixed $value): void
    {
        $this->threadFor()->putMeta($name, $value);
    }

    public function forgetMeta(string $name): void
    {
        $this->threadFor()->forgetMeta($name);
    }

    public function typing(): void
    {
        $this->threadFor()->typing();
    }

    public function mention(User|string $user): string
    {
        return $this->driver->mention($user);
    }

    protected function threadFor(?string $thread = null, ?User $user = null): Thread
    {
        return new Thread(
            $this->channelId->toThreadId($thread),
            $this->driver,
            $this->conversations,
            $user ?? $this->user,
            $this->directMessage,
            $this->bot,
        );
    }
}
