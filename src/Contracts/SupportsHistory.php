<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\ConversationKey;
use Laravel\Converse\Message;

interface SupportsHistory extends Driver
{
    /**
     * @return iterable<int, Message>
     */
    public function messages(ConversationKey $key): iterable;
}
