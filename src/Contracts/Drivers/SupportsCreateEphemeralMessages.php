<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

interface SupportsCreateEphemeralMessages extends Driver
{
    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, User $to): SentMessage;
}
