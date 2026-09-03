<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Laravel\Converse\ValueObjects\ThreadId;

class ThreadContext
{
    protected Thread|ThreadId|null $current = null;

    protected ?string $bot = null;

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function for(Thread|ThreadId $target, Closure $callback): mixed
    {
        $previous = $this->current;
        $previousBot = $this->bot;

        $this->current = $target;
        $this->bot = $target instanceof Thread ? $target->bot() : $this->bot;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
            $this->bot = $previousBot;
        }
    }

    public function thread(): ?Thread
    {
        return $this->current instanceof Thread ? $this->current : null;
    }

    public function threadId(): ?ThreadId
    {
        return $this->current instanceof Thread ? $this->current->threadId() : $this->current;
    }

    public function bot(): ?string
    {
        return $this->bot;
    }
}
