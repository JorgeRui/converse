<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Concerns;

use Laravel\Converse\Approval;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

trait RendersApprovalCards
{
    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        return $this->createMessage($thread, $approval->toCard());
    }

    public function resolveApproval(Thread $thread, SentMessage $request, bool $approved): SentMessage
    {
        $card = Approval::decisionCard($approved);

        return $this instanceof SupportsUpdateMessages
            ? $this->updateMessage($thread, $request->id(), $card)
            : $this->createMessage($thread, $card);
    }
}
