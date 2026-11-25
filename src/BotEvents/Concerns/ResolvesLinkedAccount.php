<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents\Concerns;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Laravel\Converse\Accounts\AccountLinker;

trait ResolvesLinkedAccount
{
    public function account(): ?Model
    {
        return Container::getInstance()->make(AccountLinker::class)->account($this->thread()->connection(), $this->user());
    }
}
