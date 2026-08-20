<?php

declare(strict_types=1);

namespace Laravel\Converse\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class StoresAttachments
{
    public function __construct(public ?string $disk = null) {}
}
