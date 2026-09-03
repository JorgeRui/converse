<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class MessageUpdated implements BotEvent
{
    protected Thread $thread;

    public function __construct(protected Message $message)
    {
        $this->thread = $message->thread();
    }

    public function message(): Message
    {
        return $this->message;
    }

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

    public function withMessage(Message $message): static
    {
        $event = clone $this;
        $event->message = $message;

        return $event;
    }

    public function user(): User
    {
        return $this->message->user();
    }

    public function isDirectMessage(): bool
    {
        return $this->message->isDirectMessage();
    }

    public function messageId(): ?string
    {
        return $this->message->id();
    }

    public function eventId(): ?string
    {
        return $this->message->eventId();
    }
}
