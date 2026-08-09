<?php

declare(strict_types=1);

namespace Laravel\Converse\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Debounce
{
    public function __construct(public int $milliseconds) {}
}
