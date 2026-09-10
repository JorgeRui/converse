<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class ApprovalResolved
{
    public function __construct(
        protected Thread $thread,
        protected SentMessage $request,
        protected bool $approved,
    ) {}

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function request(): SentMessage
    {
        return $this->request;
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }
}
