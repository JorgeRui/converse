<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

class ActionCallback
{
    public function __construct(public string $url, public ?string $value) {}
}
