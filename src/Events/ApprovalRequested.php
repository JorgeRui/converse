<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Laravel\Converse\Approval;
use Laravel\Converse\Thread;

class ApprovalRequested
{
    public function __construct(
        protected Thread $thread,
        protected Approval $approval,
    ) {}

    public function thread(): Thread
    {
        return $this->thread;
    }

    public function approval(): Approval
    {
        return $this->approval;
    }
}
