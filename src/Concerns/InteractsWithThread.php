<?php

declare(strict_types=1);

namespace Laravel\Converse\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

trait InteractsWithThread
{
    protected ?Thread $thread = null;

    public function withThread(Thread $thread): static
    {
        $this->thread = $thread;

        return $this;
    }

    public function thread(): Thread
    {
        return $this->thread ??= Container::getInstance()
            ->make(BotRegistrar::class)
            ->threadFor(
                $this->threadId,
                $this->author,
                directMessage: $this instanceof Message && $this->isDirectMessage,
            );
    }

    public function user(): ?Authenticatable
    {
        return $this->thread()->user();
    }
}
