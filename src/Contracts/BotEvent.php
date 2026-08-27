<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Thread;

interface BotEvent
{
    public function withThread(Thread $thread): static;

    public function thread(): Thread;
}
