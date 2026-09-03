<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use DateTimeImmutable;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class MessageDeleted implements BotEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        protected Thread $thread,
        protected string $messageId,
        protected User $user,
        protected ?DateTimeImmutable $deletedAt = null,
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
        $event = clone $this;
        $event->thread = $thread;

        return $event;
    }

    public function messageId(): string
    {
        return $this->messageId;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function deletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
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
}
