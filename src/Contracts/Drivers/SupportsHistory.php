<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsHistory extends Driver
{
    /**
     * @return iterable<int, Message>
     */
    public function messages(ThreadId $threadId): iterable;

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(ThreadId $threadId, ?int $limit = null): iterable;
}
