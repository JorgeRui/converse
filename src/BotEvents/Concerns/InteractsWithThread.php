<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Thread;

trait InteractsWithThread
{
    protected ?Thread $thread = null;

    public function withThread(Thread $thread): static
    {
        $this->thread = $thread;

        return $this;
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return array_diff_key(get_object_vars($this), ['thread' => null]);
    }

    public function thread(): Thread
    {
        return $this->thread ??= Container::getInstance()
            ->make(BotRegistrar::class)
            ->threadFor(
                $this->threadId,
                $this->author,
                directMessage: $this->isDirectMessage,
                messageId: $this->id,
            );
    }

    public function authenticatable(): ?Authenticatable
    {
        return $this->thread()->user();
    }
}
