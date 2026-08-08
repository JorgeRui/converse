<?php

declare(strict_types=1);

namespace Laravel\Converse;

class Command
{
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
