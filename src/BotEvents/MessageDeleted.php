<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use DateTimeImmutable;
use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

class MessageDeleted implements BotEvent
{
    use InteractsWithThread;

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $messageId,
        public Author $author,
        public ?Message $previous = null,
        public ?DateTimeImmutable $deletedAt = null,
        public ?string $id = null,
        public array $raw = [],
        public bool $isDirectMessage = false,
    ) {}

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return array_diff_key(get_object_vars($this), ['thread' => null]);
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        $this->threadId = $data['threadId'];
        $this->messageId = $data['messageId'];
        $this->author = $data['author'];
        $this->previous = $data['previous'];
        $this->deletedAt = $data['deletedAt'];
        $this->id = $data['id'];
        $this->raw = $data['raw'];
        $this->isDirectMessage = $data['isDirectMessage'];
        $this->thread = null;
    }
}
