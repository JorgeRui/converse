<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use ArrayIterator;
use IteratorAggregate;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeral;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplate;
use Traversable;

/** @implements IteratorAggregate<int, Tool> */
class ToolBuilder implements IteratorAggregate
{
    /** @var array<int, Tool> */
    protected array $tools = [];

    public function __construct(protected AgentContext $context) {}

    public function messages(): static
    {
        return $this->add(new Messages($this->context));
    }

    public function channelMessages(): static
    {
        return $this->add(new ChannelMessages($this->context));
    }

    public function participants(): static
    {
        return $this->add(new Participants($this->context));
    }

    public function user(): static
    {
        return $this->add(new GetUser($this->context));
    }

    public function channel(): static
    {
        return $this->add(new ChannelInfo($this->context));
    }

    public function typing(): static
    {
        return $this->add(new Typing($this->context));
    }

    public function send(bool $requireApproval = false): static
    {
        return $this->add(new SendMessage($this->context), $requireApproval);
    }

    public function slackEphemeral(bool $requireApproval = false): static
    {
        return $this->add(new SendEphemeral($this->context), $requireApproval);
    }

    /**
     * @param  array<int, string>  $templates
     */
    public function whatsAppTemplate(array $templates = [], bool $requireApproval = false): static
    {
        return $this->add(new SendTemplate($this->context, $templates), $requireApproval);
    }

    public function react(bool $requireApproval = false): static
    {
        return $this->add(new React($this->context), $requireApproval);
    }

    public function removeReaction(bool $requireApproval = false): static
    {
        return $this->add(new RemoveReaction($this->context), $requireApproval);
    }

    public function edit(bool $requireApproval = false): static
    {
        return $this->add(new EditMessage($this->context), $requireApproval);
    }

    public function delete(bool $requireApproval = false): static
    {
        return $this->add(new DeleteMessage($this->context), $requireApproval);
    }

    public function subscribe(bool $requireApproval = false): static
    {
        return $this->add(new Subscribe($this->context), $requireApproval);
    }

    public function unsubscribe(bool $requireApproval = false): static
    {
        return $this->add(new Unsubscribe($this->context), $requireApproval);
    }

    /** @return Traversable<int, Tool> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->tools);
    }

    protected function add(Tool $tool, bool $requireApproval = false): static
    {
        if ($tool instanceof Approvable) {
            $requireApproval ? $tool->requireApproval() : $tool->withoutApproval();
        }

        $this->tools[] = $tool;

        return $this;
    }
}
