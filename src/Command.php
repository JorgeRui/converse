<?php

declare(strict_types=1);

namespace Laravel\Converse;

final class Command
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ConversationKey $key,
        public string $command,
        public Author $author,
        public string $text = '',
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
