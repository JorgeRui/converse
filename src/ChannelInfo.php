<?php

declare(strict_types=1);

namespace Laravel\Converse;

class ChannelInfo
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?bool $isDirectMessage = null,
        public ?int $memberCount = null,
        public array $raw = [],
    ) {}
}
