<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;

class UpdateMessageAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $driver = $this->driverFor($thread, SupportsUpdateMessages::class, Capability::UpdateMessage);

        $edited = $this->context->for($thread, fn (): SentMessage => $driver->edit($message, $content));

        $this->conversations->updateBotMessage($thread->bot(), $message, $this->textFor($content));

        return $edited;
    }
}
