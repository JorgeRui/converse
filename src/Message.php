<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;

class Message implements BotEvent
{
    use InteractsWithThread;

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, Attachment>  $attachments
     */
    public function __construct(
        public ThreadId $threadId,
        public string $text,
        public Author $author,
        public bool $isMention = false,
        public bool $isDirectMessage = false,
        public ?string $id = null,
        public array $raw = [],
        public array $attachments = [],
    ) {}

    public function user(): ?Authenticatable
    {
        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->threadId->connection);
    }
}
