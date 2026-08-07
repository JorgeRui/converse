<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\ConversationKey;

interface SupportsTyping extends Driver
{
    public function typing(ConversationKey $key): void;
}
