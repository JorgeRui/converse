<?php

declare(strict_types=1);

namespace Laravel\Converse;

final class Reaction
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ConversationKey $key,
        public string $emoji,
        public Author $author,
        public ?string $messageId = null,
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
