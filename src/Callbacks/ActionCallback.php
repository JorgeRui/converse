<?php

declare(strict_types=1);

namespace Laravel\Converse\Callbacks;

class ActionCallback
{
    public function __construct(public string $url, public ?string $value) {}
}
