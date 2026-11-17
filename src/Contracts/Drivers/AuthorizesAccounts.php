<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\User;

interface AuthorizesAccounts extends KeysAccounts
{
    public function authorizationUrl(string $redirectUrl, string $state): string;

    public function authorizedUser(string $code, string $redirectUrl): User;
}
