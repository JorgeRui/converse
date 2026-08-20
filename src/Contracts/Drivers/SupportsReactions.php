<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\SentMessage;

interface SupportsReactions extends Driver
{
    public function react(SentMessage $message, Emoji|string $emoji): void;

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void;
}
