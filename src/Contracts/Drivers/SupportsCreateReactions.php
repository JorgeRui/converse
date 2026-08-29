<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\SentMessage;

interface SupportsCreateReactions extends Driver
{
    public function react(SentMessage $message, Emoji|string $emoji): void;
}
