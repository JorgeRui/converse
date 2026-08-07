<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Converse\Conversation;
use RuntimeException;

class AgentContext
{
    protected ?Conversation $conversation = null;

    public function enter(Conversation $conversation): void
    {
        $this->conversation = $conversation;
    }

    public function leave(): void
    {
        $this->conversation = null;
    }

    public function conversation(): Conversation
    {
        return $this->conversation
            ?? throw new RuntimeException('Converse tools may only be used while handling a Converse agent event.');
    }
}
