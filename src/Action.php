<?php

declare(strict_types=1);

namespace Laravel\Converse;

final class Action
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ConversationKey $key,
        public string $actionId,
        public Author $author,
        public ?string $value = null,
        public ?string $messageId = null,
        public ?string $id = null,
        public array $raw = [],
    ) {}
}
