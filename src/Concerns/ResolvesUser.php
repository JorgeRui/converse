<?php

declare(strict_types=1);

namespace Laravel\Converse\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\BotRegistrar;

trait ResolvesUser
{
    public function user(): ?Authenticatable
    {
        return Container::getInstance()
            ->make(BotRegistrar::class)
            ->resolveUser($this->author, $this->threadId->connection);
    }
}
