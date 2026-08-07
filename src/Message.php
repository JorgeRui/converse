<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;

final class Message
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ConversationKey $key,
        public string $text,
        public Author $author,
        public bool $isMention = false,
        public bool $isDirectMessage = false,
        public ?string $id = null,
        public array $raw = [],
    ) {}

    public function user(): ?Authenticatable
    {
        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->key->connection);
    }
}
