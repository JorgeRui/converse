<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;

interface SupportsDeleteReactions extends Driver
{
    public function deleteReaction(Thread $thread, string $messageId, Emoji|string $emoji): void;
}
