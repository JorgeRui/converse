<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Message;
use Laravel\Converse\ThreadId;

interface SupportsHistory extends Driver
{
    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable;
}
