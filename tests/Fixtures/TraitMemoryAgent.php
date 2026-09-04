<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

class TraitMemoryAgent implements Agent
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): string
    {
        return 'Remember the conversation.';
    }
}
