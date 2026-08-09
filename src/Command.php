<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Laravel\Converse\Concerns\InteractsWithThread;
use Laravel\Converse\Concerns\ResolvesUser;
use Laravel\Converse\Contracts\BotEvent;

class Command implements BotEvent
{
    use InteractsWithThread;
    use ResolvesUser;

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $command,
        public Author $author,
        public string $text = '',
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
