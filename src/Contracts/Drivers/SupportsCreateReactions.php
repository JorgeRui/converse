<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\SentMessage;

interface SupportsCreateReactions extends Driver
{
    public function createReaction(SentMessage $message, Emoji|string $emoji): void;
}
