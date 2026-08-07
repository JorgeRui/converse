<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Ai\StreamAdapter;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Contracts\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsStreaming;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\State\ConversationStore;
use RuntimeException;

class Conversation
{
    public function __construct(
        public ConversationKey $key,
        protected Driver $driver,
        protected ConversationStore $store,
        public ?Author $author = null,
    ) {}

    public function connection(): string
    {
        return $this->key->connection;
    }

    public function platform(): string
    {
        return $this->driver->platform();
    }

    public function send(Card|string $content): SentMessage
    {
        return $this->driver->send($this->key, $content);
    }

    public function sendEphemeral(Card|string $content): SentMessage
    {
        return $this->driver instanceof SupportsEphemeralMessages
            ? $this->driver->sendEphemeral($this->key, $content, $this->author)
            : $this->send($content);
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        return $this->driver->edit($message, $content);
    }

    public function stream(mixed $stream): SentMessage
    {
        if (! $this->driver instanceof SupportsStreaming) {
            throw new RuntimeException("The [{$this->key->connection}] connection does not support streaming.");
        }

        return $this->driver->stream($this->key, StreamAdapter::deltas($stream));
    }

    public function subscribe(): void
    {
        $this->store->subscribe($this->key);
    }

    public function unsubscribe(): void
    {
        $this->store->unsubscribe($this->key);
    }

    public function isSubscribed(): bool
    {
        return $this->store->isSubscribed($this->key);
    }

    public function state(?string $name = null, mixed $default = null): mixed
    {
        $state = $this->store->state($this->key);

        return $name === null ? $state : ($state[$name] ?? $default);
    }

    public function putState(string $name, mixed $value): void
    {
        $this->store->putState($this->key, $name, $value);
    }

    public function forgetState(string $name): void
    {
        $this->store->forgetState($this->key, $name);
    }

    public function typing(): void
    {
        if ($this->driver instanceof SupportsTyping) {
            $this->driver->typing($this->key);
        }
    }

    public function supportsReactions(): bool
    {
        return $this->driver instanceof SupportsReactions;
    }

    public function react(SentMessage $message, string $emoji): void
    {
        if (! $this->driver instanceof SupportsReactions) {
            throw new RuntimeException("The [{$this->key->connection}] connection does not support reactions.");
        }

        $this->driver->react($message, $emoji);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return $this->driver instanceof SupportsHistory ? $this->driver->messages($this->key) : [];
    }

    public function user(): ?Authenticatable
    {
        if ($this->author === null) {
            return null;
        }

        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->key->connection);
    }
}
