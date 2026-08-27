<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\Author;

interface SupportsUserLookup extends Driver
{
    public function userInfo(string $id): ?Author;
}
