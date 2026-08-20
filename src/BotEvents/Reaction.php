<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\BotEvents\Concerns\InteractsWithThread;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

class Reaction implements BotEvent
{
    use InteractsWithThread;

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $emoji,
        public Author $author,
        public ?string $messageId = null,
        public bool $added = true,
        public ?string $id = null,
        public array $raw = [],
        public bool $isDirectMessage = false,
    ) {}

    public function is(Emoji|string $emoji): bool
    {
        return Emoji::unicode($this->emoji) === Emoji::unicode($emoji);
    }
}
