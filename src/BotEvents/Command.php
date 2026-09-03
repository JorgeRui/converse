<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class Command implements BotEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        protected Thread $thread,
        protected string $command,
        protected User $user,
        protected string $text = '',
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
        $command = clone $this;
        $command->thread = $thread;

        return $command;
    }

    public function command(): string
    {
        return $this->command;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function text(): string
    {
        return $this->text;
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
