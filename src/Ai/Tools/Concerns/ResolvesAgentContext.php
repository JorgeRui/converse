<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Illuminate\Container\Container;
use Laravel\Converse\Ai\AgentContext;

trait ResolvesAgentContext
{
    protected AgentContext $context;

    public function __construct(?AgentContext $context = null)
    {
        $this->context = $context ?? Container::getInstance()->make(AgentContext::class);
    }
}
