<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class Action implements BotEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        protected Thread $thread,
        protected string $actionId,
        protected User $user,
        protected ?string $value = null,
        protected ?string $messageId = null,
        protected ?string $id = null,
        protected array $raw = [],
        protected bool $isDirectMessage = false,
    ) {}

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function withThread(Thread $thread): static
    {
        $this->thread = $thread;

        return $this;
    }

    public function actionId(): string
    {
        return $this->actionId;
    }

    public function user(): User
    {
        return $this->user;
    }

    public function value(): ?string
    {
        return $this->value;
    }

    public function withValue(?string $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function messageId(): ?string
    {
        return $this->messageId;
    }

    public function id(): ?string
    {
        return $this->id;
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
