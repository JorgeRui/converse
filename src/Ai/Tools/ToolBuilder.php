<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use ArrayIterator;
use IteratorAggregate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;
use Traversable;

/** @implements IteratorAggregate<int, Tool> */
class ToolBuilder implements IteratorAggregate
{
    /** @var array<int, Tool> */
    protected array $tools = [];

    public function __construct(protected AgentContext $context) {}

    public function messages(): static
    {
        $this->tools[] = new Messages($this->context);

        return $this;
    }

    public function send(bool $requireApproval = true): static
    {
        $tool = new SendMessage($this->context);

        $this->tools[] = $requireApproval ? $tool->requireApproval() : $tool->withoutApproval();

        return $this;
    }

    public function react(bool $requireApproval = true): static
    {
        $tool = new React($this->context);

        $this->tools[] = $requireApproval ? $tool->requireApproval() : $tool->withoutApproval();

        return $this;
    }

    /** @return Traversable<int, Tool> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->tools);
    }
}
