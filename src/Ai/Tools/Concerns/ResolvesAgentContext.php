<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Illuminate\Container\Container;
use Laravel\Converse\Ai\AgentContext;

trait ResolvesAgentContext
{
    protected function context(): AgentContext
    {
        return Container::getInstance()->make(AgentContext::class);
    }
}
