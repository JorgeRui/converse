<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Concerns\ResolvesUser;
use Laravel\Converse\Contracts\BotEvent;

class Message implements BotEvent
{
    use InteractsWithThread;
    use ResolvesUser;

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
}
