<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use Laravel\Converse\Thread;
use RuntimeException;

class AgentContext
{
    protected ?Thread $thread = null;

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function for(Thread $thread, Closure $callback): mixed
    {
        $this->thread = $thread;

        try {
            return $callback();
        } finally {
            $this->thread = null;
        }
    }

    public function thread(): Thread
    {
        return $this->thread
            ?? throw new RuntimeException('Converse tools may only be used while handling a Converse agent event.');
    }
}
