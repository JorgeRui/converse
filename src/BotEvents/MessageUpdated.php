<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

class MessageUpdated implements BotEvent
{
    use InteractsWithThread;

    public ThreadId $threadId;

    public Author $author;

    public bool $isDirectMessage;

    public ?string $id;

    public function __construct(public Message $message, public ?Message $previous = null)
    {
        $this->threadId = $message->threadId;
        $this->author = $message->author;
        $this->isDirectMessage = $message->isDirectMessage;
        $this->id = $message->eventId;
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return array_diff_key(get_object_vars($this), ['thread' => null]);
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        $this->message = $data['message'];
        $this->previous = $data['previous'];
        $this->threadId = $data['threadId'];
        $this->author = $data['author'];
        $this->isDirectMessage = $data['isDirectMessage'];
        $this->id = $data['id'];
        $this->thread = null;
    }
}
