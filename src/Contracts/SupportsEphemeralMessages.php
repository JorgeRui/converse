<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface SupportsEphemeralMessages extends Driver
{
    public function sendEphemeral(ThreadId $threadId, Card|string $content, ?Author $to = null): SentMessage;
}
