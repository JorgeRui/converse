<?php

declare(strict_types=1);

namespace Laravel\Converse;

final class Author
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $username = null,
        public bool $isBot = false,
        public array $raw = [],
    ) {}
}
