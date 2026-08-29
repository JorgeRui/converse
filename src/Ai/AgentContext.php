<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Thread;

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
        $previous = $this->thread;
        $this->thread = $thread;

        try {
            return $callback();
        } finally {
            $this->thread = $previous;
        }
    }

    public function active(): bool
    {
        return $this->thread instanceof Thread;
    }

    public function thread(): Thread
    {
        return $this->thread
            ?? throw new AgentException('Converse tools may only be used while handling a Converse agent event.');
    }
}
