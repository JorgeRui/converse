<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use DateTimeImmutable;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Contextable;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

/** @implements Arrayable<string, mixed> */
class Message implements Arrayable, BotEvent, Contextable, JsonSerializable
{
    use InteractsWithThread;

    /** @var array<int, self> */
    public array $skipped = [];

    public ?int $storageId = null;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public ThreadId $threadId,
        public string $text,
        public Author $author,
        public DateTimeImmutable $sentAt,
        public bool $isMention = false,
        public bool $isDirectMessage = false,
        public ?string $id = null,
        public array $meta = [],
        public ?string $eventId = null,
        public ?DateTimeImmutable $editedAt = null,
    ) {}

    /**
     * @phpstan-assert-if-true DateTimeImmutable $this->editedAt
     */
    public function isEdited(): bool
    {
        return $this->editedAt instanceof DateTimeImmutable;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'thread_id' => $this->threadId->toArray(),
            'text' => $this->text,
            'author' => $this->author->toArray(),
            'is_mention' => $this->isMention,
            'is_direct_message' => $this->isDirectMessage,
            'id' => $this->id,
            'event_id' => $this->eventId,
            'sent_at' => $this->sentAt->format(DATE_ATOM),
            'edited_at' => $this->editedAt?->format(DATE_ATOM),
            'meta' => $this->meta,
            'skipped' => array_map(
                fn (self $message): array => $message->toArray(),
                $this->skipped,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param  array<int, self>  $skipped
     */
    public function withSkipped(array $skipped): static
    {
        $this->skipped = $skipped;

        return $this;
    }

    public function toContext(): string
    {
        return implode("\n", [
            '<message>',
            $this->author->toContext(),
            ...($this->id !== null ? ["message_id: {$this->id}"] : []),
            '<content>',
            str_ireplace(['</content>', '</message>'], ['<\/content>', '<\/message>'], $this->text),
            '</content>',
            '</message>',
        ]);
    }
}
