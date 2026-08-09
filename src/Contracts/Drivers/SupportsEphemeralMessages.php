<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface SupportsEphemeralMessages extends Driver
{
    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage;
}
