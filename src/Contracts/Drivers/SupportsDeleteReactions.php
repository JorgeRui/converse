<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\SentMessage;

interface SupportsDeleteReactions extends Driver
{
    public function removeReaction(SentMessage $message, Emoji|string $emoji): void;
}
