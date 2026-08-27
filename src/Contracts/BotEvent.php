<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Thread;

interface BotEvent
{
    public function withThread(Thread $thread): static;

    public function thread(): Thread;

    /**
     * @return Authenticatable|array<string, mixed>|null
     */
    public function user(): Authenticatable|array|null;
}
