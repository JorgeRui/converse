<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Concerns\ResolvesUser;
use Laravel\Converse\Contracts\BotEvent;

class Reaction implements BotEvent
{
    use InteractsWithThread;
    use ResolvesUser;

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
    ) {}

    public function is(Emoji|string $emoji): bool
    {
        return Emoji::unicode($this->emoji) === Emoji::unicode($emoji);
    }
}
