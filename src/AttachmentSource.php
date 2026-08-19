<?php

declare(strict_types=1);

namespace Laravel\Converse;

final readonly class AttachmentSource
{
    public function __construct(
        public string $type,
        public string $value,
        public ?string $context = null,
    ) {}
}
