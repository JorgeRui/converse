<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class CreateReactionAction extends Action
{
    public function handle(Thread $thread, SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor($thread, SupportsCreateReactions::class, Capability::CreateReaction)->createReaction($message, $emoji);
    }
}
