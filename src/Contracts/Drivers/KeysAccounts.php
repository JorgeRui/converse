<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\User;

interface KeysAccounts extends Driver
{
    public function accountKey(User $user): ?string;
}
