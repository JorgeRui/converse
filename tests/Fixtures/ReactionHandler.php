<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\HandlesReactions;

class ReactionHandler implements HandlesReactions
{
    /** @var array<int, Reaction> */
    public static array $handled = [];

    public function handleReaction(Reaction $reaction): void
    {
        static::$handled[] = $reaction;
    }
}
