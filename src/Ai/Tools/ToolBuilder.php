<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use ArrayIterator;
use IteratorAggregate;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplateMessage;
use Traversable;

/** @implements IteratorAggregate<int, Tool> */
class ToolBuilder implements IteratorAggregate
{
    /** @var array<int, Tool> */
    protected array $tools = [];

    public function __construct(protected AgentContext $context) {}

    public function threadContext(): static
    {
        return $this->messages()->participants()->user()->channel();
    }

    public function messages(): static
    {
        return $this->add(new GetThreadMessages($this->context));
    }

    public function channelMessages(): static
    {
        return $this->add(new GetChannelMessages($this->context));
    }

    public function participants(): static
    {
        return $this->add(new ListParticipants($this->context));
    }

    public function user(): static
    {
        return $this->add(new GetUser($this->context));
    }

    public function channel(): static
    {
        return $this->add(new GetChannelInfo($this->context));
    }

    public function typing(): static
    {
        return $this->add(new UpdateAgentStatus($this->context));
    }

    public function send(bool $requireApproval = false): static
    {
        return $this->add(new SendMessage($this->context), $requireApproval);
    }

    public function slackEphemeral(bool $requireApproval = false): static
    {
        return $this->add(new SendEphemeralMessage($this->context), $requireApproval);
    }

    /**
     * @param  array<int, string>  $templates
     */
    public function whatsAppTemplate(array $templates = [], bool $requireApproval = false): static
    {
        return $this->add(new SendTemplateMessage($this->context, $templates), $requireApproval);
    }

    public function react(bool $requireApproval = false): static
    {
        return $this->add(new ReactToMessage($this->context), $requireApproval);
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
        return $this->add(new SubscribeToThread($this->context), $requireApproval);
    }

    public function unsubscribe(bool $requireApproval = false): static
    {
        return $this->add(new UnsubscribeFromThread($this->context), $requireApproval);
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
