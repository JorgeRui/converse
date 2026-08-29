<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Laravel\Converse\ValueObjects\ThreadId;

class ThreadContext
{
    protected Thread|ThreadId|null $current = null;

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function for(Thread|ThreadId $target, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->current = $target;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    public function thread(): ?Thread
    {
        return $this->current instanceof Thread ? $this->current : null;
    }

    public function threadId(): ?ThreadId
    {
        return $this->current instanceof Thread ? $this->current->threadId : $this->current;
    }
}
