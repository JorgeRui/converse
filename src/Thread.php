<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Ai\StreamAdapter;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsStreaming;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\State\ThreadStore;
use RuntimeException;

class Thread
{
    protected ?Authenticatable $user = null;

    protected bool $userResolved = false;

    public function __construct(
        public ThreadId $threadId,
        protected Driver $driver,
        protected ThreadStore $store,
        public ?Author $author = null,
        protected bool $directMessage = false,
    ) {}

    public function connection(): string
    {
        return $this->threadId->connection;
    }

    public function platform(): string
    {
        return $this->driver->platform();
    }

    public function isDirectMessage(): bool
    {
        return $this->directMessage;
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function send(Card|Markdown|string $content, array $attachments = []): SentMessage
    {
        return $this->deliver($this->threadId, $content, $attachments);
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendToChannel(Card|Markdown|string $content, array $attachments = []): SentMessage
    {
        return $this->deliver(
            new ThreadId($this->threadId->connection, $this->threadId->channel),
            $content,
            $attachments,
        );
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    protected function deliver(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        if ($attachments === []) {
            return $this->driver->send($threadId, $content);
        }

        if (! $this->driver instanceof SupportsAttachments) {
            throw new RuntimeException("The [{$threadId->connection}] connection does not support attachments.");
        }

        return $this->driver->sendAttachments($threadId, $content, $attachments);
    }

    public function sendEphemeral(Card|Markdown|string $content): SentMessage
    {
        if ($this->author instanceof Author && $this->driver instanceof SupportsEphemeralMessages) {
            return $this->driver->sendEphemeral($this->threadId, $content, $this->author);
        }

        if ($this->directMessage) {
            return $this->send($content);
        }

        if (! $this->author instanceof Author) {
            throw new RuntimeException('Cannot send an ephemeral message without a recipient.');
        }

        if (! $this->driver instanceof SupportsDirectMessages) {
            throw new RuntimeException("The [{$this->threadId->connection}] connection does not support ephemeral messages or direct messages.");
        }

        $directMessage = $this->driver->openDirectMessage($this->author->id);

        return $this->driver->send(
            new ThreadId($this->threadId->connection, $directMessage->channel, $directMessage->thread),
            $content,
        );
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $this->driver->edit($message, $content);
    }

    public function delete(SentMessage $message): void
    {
        if (! $this->driver instanceof SupportsMessageDeletion) {
            throw new RuntimeException("The [{$this->threadId->connection}] connection does not support deleting messages.");
        }

        $this->driver->delete($message);
    }

    public function stream(mixed $stream): SentMessage
    {
        if (! $this->driver instanceof SupportsStreaming) {
            throw new RuntimeException("The [{$this->threadId->connection}] connection does not support streaming.");
        }

        return $this->driver->stream($this->threadId, StreamAdapter::deltas($stream));
    }

    public function subscribe(): void
    {
        $this->store->subscribe($this->threadId);
    }

    public function unsubscribe(): void
    {
        $this->store->unsubscribe($this->threadId);
    }

    public function isSubscribed(): bool
    {
        return $this->store->isSubscribed($this->threadId);
    }

    public function state(?string $name = null, mixed $default = null): mixed
    {
        $state = $this->store->state($this->threadId);

        return $name === null ? $state : ($state[$name] ?? $default);
    }

    public function putState(string $name, mixed $value): void
    {
        $this->store->putState($this->threadId, $name, $value);
    }

    public function forgetState(string $name): void
    {
        $this->store->forgetState($this->threadId, $name);
    }

    public function typing(): void
    {
        if ($this->driver instanceof SupportsTyping) {
            $this->driver->typing($this->threadId);
        }
    }

    public function supportsReactions(): bool
    {
        return $this->driver instanceof SupportsReactions;
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        if (! $this->driver instanceof SupportsReactions) {
            throw new RuntimeException("The [{$this->threadId->connection}] connection does not support reactions.");
        }

        $this->driver->react($message, $emoji);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        if (! $this->driver instanceof SupportsReactions) {
            throw new RuntimeException("The [{$this->threadId->connection}] connection does not support reactions.");
        }

        $this->driver->removeReaction($message, $emoji);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return $this->driver instanceof SupportsHistory ? $this->driver->messages($this->threadId) : [];
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(): iterable
    {
        return $this->driver instanceof SupportsHistory ? $this->driver->allMessages($this->threadId) : [];
    }

    /**
     * @return array<int, Author>
     */
    public function participants(): array
    {
        $participants = [];

        foreach ($this->allMessages() as $message) {
            if (! $message->author->isBot && $message->author->id !== '') {
                $participants[$message->author->id] ??= $message->author;
            }
        }

        return array_values($participants);
    }

    public function channelInfo(): ?ChannelInfo
    {
        return $this->driver instanceof SupportsChannelInfo
            ? $this->driver->channelInfo($this->threadId)
            : null;
    }

    public function mention(Author|string $user): string
    {
        return $this->driver->mention($user);
    }

    public function user(): ?Authenticatable
    {
        if (! $this->author instanceof Author || $this->userResolved) {
            return $this->user;
        }

        $this->userResolved = true;

        return $this->user = Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->threadId->connection);
    }
}
