<?php

declare(strict_types=1);

namespace Laravel\Converse;

use DateTimeImmutable;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;

/** @implements Arrayable<string, mixed> */
class Message implements Arrayable, BotEvent, JsonSerializable
{
    use InteractsWithThread;

    /** @var array<int, self> */
    public array $skipped = [];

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
        public ?string $eventId = null,
        public ?DateTimeImmutable $sentAt = null,
        public ?DateTimeImmutable $editedAt = null,
    ) {}

    public function deduplicationId(): ?string
    {
        return $this->isEdited()
            ? ($this->eventId ?? $this->id)
            : ($this->id ?? $this->eventId);
    }

    public function isEdited(): bool
    {
        return $this->editedAt instanceof \DateTimeImmutable;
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
            'sent_at' => $this->sentAt?->format(DATE_ATOM),
            'edited_at' => $this->editedAt?->format(DATE_ATOM),
            'raw' => $this->raw,
            'attachments' => array_map(
                fn (Attachment $attachment): array => $attachment->toArray(),
                $this->attachments,
            ),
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

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'threadId' => $this->threadId,
            'text' => $this->text,
            'author' => $this->author,
            'isMention' => $this->isMention,
            'isDirectMessage' => $this->isDirectMessage,
            'id' => $this->id,
            'raw' => $this->raw,
            'attachments' => $this->attachments,
            'eventId' => $this->eventId,
            'sentAt' => $this->sentAt,
            'editedAt' => $this->editedAt,
            'skipped' => $this->skipped,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->threadId = $data['threadId'];
        $this->text = $data['text'];
        $this->author = $data['author'];
        $this->isMention = $data['isMention'];
        $this->isDirectMessage = $data['isDirectMessage'];
        $this->id = $data['id'];
        $this->raw = $data['raw'];
        $this->attachments = $data['attachments'];
        $this->eventId = is_string($data['eventId'] ?? null) ? $data['eventId'] : null;
        $this->sentAt = ($data['sentAt'] ?? null) instanceof DateTimeImmutable ? $data['sentAt'] : null;
        $this->editedAt = ($data['editedAt'] ?? null) instanceof DateTimeImmutable ? $data['editedAt'] : null;
        $this->skipped = is_array($data['skipped'] ?? null) ? $data['skipped'] : [];
        $this->thread = null;
    }
}
