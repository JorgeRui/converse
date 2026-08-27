<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class MessageUpdated implements BotEvent
{
    use InteractsWithThread;

    public ThreadId $threadId;

    public User $user;

    public bool $isDirectMessage;

    public ?string $id;

    public function __construct(public Message $message, public ?Message $previous = null)
    {
        $this->threadId = $message->threadId;
        $this->user = $message->user;
        $this->isDirectMessage = $message->isDirectMessage;
        $this->id = $message->eventId;
    }
}
