<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use DateTimeImmutable;
use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class MessageDeleted implements BotEvent
{
    use InteractsWithThread;

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $messageId,
        public User $user,
        public ?Message $previous = null,
        public ?DateTimeImmutable $deletedAt = null,
        public ?string $id = null,
        public array $raw = [],
        public bool $isDirectMessage = false,
    ) {}
}
