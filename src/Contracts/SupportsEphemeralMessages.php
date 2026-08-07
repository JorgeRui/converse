<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\SentMessage;

interface SupportsEphemeralMessages extends Driver
{
    public function sendEphemeral(ConversationKey $key, Card|string $content, ?Author $to = null): SentMessage;
}
