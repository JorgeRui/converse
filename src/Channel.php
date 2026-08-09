<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\State\ThreadStore;
use RuntimeException;

class Channel
{
    use Macroable;

    public function __construct(
        public ChannelId $channelId,
        protected Driver $driver,
        protected ThreadStore $store,
        public ?Author $author = null,
        protected bool $directMessage = false,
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

    public function thread(string $thread): Thread
    {
        return new Thread(
            $this->channelId->toThreadId($thread),
            $this->driver,
            $this->store,
            $this->author,
            $this->directMessage,
        );
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function send(Card|Markdown|string $content, array $attachments = []): SentMessage
    {
        $threadId = $this->channelId->toThreadId();

        if ($attachments === []) {
            return $this->driver->send($threadId, $content);
        }

        if (! $this->driver instanceof SupportsAttachments) {
            throw new RuntimeException("The [{$this->channelId->connection}] connection does not support attachments.");
        }

        return $this->driver->sendAttachments($threadId, $content, $attachments);
    }

    public function sendEphemeral(Card|Markdown|string $content, Author|string $recipient): SentMessage
    {
        $author = $recipient instanceof Author ? $recipient : new Author($recipient);

        if ($this->driver instanceof SupportsEphemeralMessages) {
            return $this->driver->sendEphemeral($this->channelId->toThreadId(), $content, $author);
        }

        if ($this->directMessage) {
            return $this->send($content);
        }

        if (! $this->driver instanceof SupportsDirectMessages) {
            throw new RuntimeException("The [{$this->channelId->connection}] connection does not support ephemeral messages or direct messages.");
        }

        $directMessage = $this->driver->openDirectMessage($author->id);

        return $this->driver->send(
            new ThreadId($this->channelId->connection, $directMessage->channel, $directMessage->thread),
            $content,
        );
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return $this->driver instanceof SupportsHistory
            ? $this->driver->messages($this->channelId->toThreadId())
            : [];
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(): iterable
    {
        return $this->driver instanceof SupportsHistory
            ? $this->driver->allMessages($this->channelId->toThreadId())
            : [];
    }

    public function info(): ?ChannelInfo
    {
        return $this->driver instanceof SupportsChannelInfo
            ? $this->driver->channelInfo($this->channelId)
            : null;
    }

    public function state(?string $name = null, mixed $default = null): mixed
    {
        $state = $this->store->state($this->channelId->toThreadId());

        return $name === null ? $state : ($state[$name] ?? $default);
    }

    public function putState(string $name, mixed $value): void
    {
        $this->store->putState($this->channelId->toThreadId(), $name, $value);
    }

    public function forgetState(string $name): void
    {
        $this->store->forgetState($this->channelId->toThreadId(), $name);
    }

    public function typing(): void
    {
        if ($this->driver instanceof SupportsTyping) {
            $this->driver->typing($this->channelId->toThreadId());
        }
    }

    public function mention(Author|string $user): string
    {
        return $this->driver->mention($user);
    }
}
