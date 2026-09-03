<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Thread;

class UpdateStatusAction extends Action
{
    public function handle(Thread $thread, ?string $status = null): void
    {
        rescue(function () use ($thread, $status): void {
            $this->optionalDriverFor($thread, SupportsUpdateStatuses::class)
                ?->typing($thread->threadId(), $thread->messageId(), $status);
        });
    }
}
