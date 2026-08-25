<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Thread;

interface BotEvent
{
    public function withThread(Thread $thread): static;

    public function thread(): Thread;

    public function authenticatable(): ?Authenticatable;
}
