<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\ConversationKey;
use Laravel\Converse\SentMessage;

interface SupportsStreaming extends Driver
{
    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ConversationKey $key, iterable $deltas): SentMessage;
}
