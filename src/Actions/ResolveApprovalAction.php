<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Approval;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class ResolveApprovalAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, SentMessage $request, bool $approved): SentMessage
    {
        $driver = $thread->driver();
        $text = Approval::decisionCard($approved)->fallbackText();

        $sent = $this->context->for($thread, fn (): SentMessage => $driver->resolveApproval($thread, $request, $approved));

        $sent->id() === $request->id()
            ? $this->conversations->updateBotMessage($thread->bot(), $thread, $request->id(), $text)
            : $this->conversations->storeBotMessage($thread->bot(), $sent, $text);

        return $sent;
    }
}
