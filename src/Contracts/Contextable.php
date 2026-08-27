<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

interface Contextable
{
    public function toContext(): string;
}
