<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\User;

interface SupportsUserLookup extends Driver
{
    public function userInfo(string $id): ?User;
}
