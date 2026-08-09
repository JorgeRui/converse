<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface SupportsStreaming extends Driver
{
    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage;
}
