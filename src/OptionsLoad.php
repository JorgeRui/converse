<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;

class OptionsLoad
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public ThreadId $threadId,
        public string $inputId,
        public string $query,
        public Author $author,
        public ?string $modalId = null,
        public ?string $metadata = null,
        public ?string $viewId = null,
        public ?string $blockId = null,
        public array $raw = [],
    ) {}

    public function user(): ?Authenticatable
    {
        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->threadId->connection);
    }
}
