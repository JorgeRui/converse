<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;

interface SupportsMessageEditing extends Driver
{
    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage;
}
