<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class Reaction implements BotEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        protected Thread $thread,
        protected string $emoji,
        protected User $user,
        protected ?string $messageId = null,
        protected bool $added = true,
        protected ?string $eventId = null,
        protected array $raw = [],
        protected bool $isDirectMessage = false,
    ) {}

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function withThread(Thread $thread): static
    {
        $reaction = clone $this;
        $reaction->thread = $thread;

        return $reaction;
    }

    public function emoji(): string
    {
        return $this->emoji;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function messageId(): ?string
    {
        return $this->messageId;
    }

    public function isAdded(): bool
    {
        return $this->added;
    }

    public function eventId(): ?string
    {
        return $this->eventId;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }

    public function isDirectMessage(): bool
    {
        return $this->isDirectMessage;
    }

    public function is(Emoji|string $emoji): bool
    {
        return Emoji::unicode($this->emoji) === Emoji::unicode($emoji);
    }
}
