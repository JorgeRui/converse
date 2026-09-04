<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;

class ReactingDriver extends BareReactingDriver implements SupportsCreateReactions, SupportsDeleteReactions
{
    /** @var array<int, array{Thread, string, Emoji|string}> */
    public array $reactions = [];

    /** @var array<int, array{Thread, string, Emoji|string}> */
    public array $removedReactions = [];

    public function createReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->reactions[] = [$thread, $messageId, $emoji];
    }

    public function deleteReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->removedReactions[] = [$thread, $messageId, $emoji];
    }
}
