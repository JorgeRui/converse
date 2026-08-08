<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Reaction;

interface HandlesReactions
{
    public function handleReaction(Reaction $reaction): void;
}
