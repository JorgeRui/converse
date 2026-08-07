<?php

declare(strict_types=1);

namespace Laravel\Converse;

final class SentMessage
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ConversationKey $key,
        public string $id,
        public array $raw = [],
    ) {}
}
