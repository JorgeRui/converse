<?php

declare(strict_types=1);

namespace Laravel\Converse;

class SentMessage
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ThreadId $threadId,
        public string $id,
        public array $raw = [],
    ) {}
}
