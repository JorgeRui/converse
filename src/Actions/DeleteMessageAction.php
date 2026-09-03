<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\SentMessage;

class DeleteMessageAction extends Action
{
    public function __construct(protected ConversationStore $conversations) {}

    public function handle(Thread $thread, SentMessage $message): void
    {
        $this->driverFor($thread, SupportsDeleteMessages::class, Capability::DeleteMessage)->delete($message);

        $this->conversations->deleteBotMessage($thread->bot(), $message);
    }
}
