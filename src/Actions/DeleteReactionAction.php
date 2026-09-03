<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\SentMessage;

class DeleteReactionAction extends Action
{
    public function handle(Thread $thread, SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor($thread, SupportsDeleteReactions::class, Capability::DeleteReaction)->removeReaction($message, $emoji);
    }
}
