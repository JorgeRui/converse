<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Approval;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Events\ApprovalRequested;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class RequestApprovalAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Approval $approval): SentMessage
    {
        $driver = $thread->driver();

        $sent = $this->sentBy($thread, $this->context->for($thread, fn (): SentMessage => $driver->requestApproval($thread, $approval)));

        $this->conversations->storeBotMessage($sent, $approval->summary());

        event(new ApprovalRequested($thread, $approval, $sent));

        return $sent;
    }
}
