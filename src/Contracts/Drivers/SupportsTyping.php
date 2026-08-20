<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsTyping extends Driver
{
    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void;
}
