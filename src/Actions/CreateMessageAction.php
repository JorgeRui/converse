<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

class CreateMessageAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Card|Markdown|string $content, ?ThreadId $to = null): SentMessage
    {
        $driver = $this->driverFor($thread, Driver::class);
        $threadId = $to ?? $thread->threadId();

        $sent = $this->context->for($thread, fn (): SentMessage => $driver->send($threadId, $content));

        $this->conversations->storeBotMessage($thread->bot(), $sent, $this->textFor($content));

        return $sent;
    }
}
