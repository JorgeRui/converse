<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;

class PersistentMemoryAgent implements Agent, RemembersConversations
{
    use Promptable;
    use RemembersConversationsConcern;

    public function instructions(): string
    {
        return 'Remember the conversation.';
    }
}
