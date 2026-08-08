<?php

declare(strict_types=1);

namespace Laravel\Converse;

class Action
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $actionId,
        public Author $author,
        public ?string $value = null,
        public ?string $messageId = null,
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
