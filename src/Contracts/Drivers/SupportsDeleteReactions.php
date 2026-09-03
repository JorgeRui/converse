<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\SentMessage;

interface SupportsDeleteReactions extends Driver
{
    public function deleteReaction(SentMessage $message, Emoji|string $emoji): void;
}
