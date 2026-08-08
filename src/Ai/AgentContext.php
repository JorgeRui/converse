<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Converse\Thread;
use RuntimeException;

class AgentContext
{
    protected ?Thread $thread = null;

    public function enter(Thread $thread): void
    {
        $this->thread = $thread;
    }

    public function leave(): void
    {
        $this->thread = null;
    }

    public function thread(): Thread
    {
        return $this->thread
            ?? throw new RuntimeException('Converse tools may only be used while handling a Converse agent event.');
    }
}
