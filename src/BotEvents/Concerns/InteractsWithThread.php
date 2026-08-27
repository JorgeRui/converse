<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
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
        return Arr::except(get_object_vars($this), 'thread');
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

    /**
     * @return Authenticatable|array<string, mixed>|null
     */
    public function user(): Authenticatable|array|null
    {
        return $this->thread()->user();
    }
}
