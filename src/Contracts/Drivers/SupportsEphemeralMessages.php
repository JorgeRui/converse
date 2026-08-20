<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsEphemeralMessages extends Driver
{
    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage;
}
