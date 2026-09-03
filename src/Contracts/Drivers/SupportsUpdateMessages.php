<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;

interface SupportsUpdateMessages extends Driver
{
    public function updateMessage(SentMessage $message, Card|Markdown|string $content): SentMessage;
}
