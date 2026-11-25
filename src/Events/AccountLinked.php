<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Illuminate\Database\Eloquent\Model;
use Laravel\Converse\Models\LinkedAccount;

class AccountLinked
{
    public function __construct(protected LinkedAccount $linkedAccount, protected Model $account) {}

    public function linkedAccount(): LinkedAccount
    {
        return $this->linkedAccount;
    }

    public function account(): Model
    {
        return $this->account;
    }
}
