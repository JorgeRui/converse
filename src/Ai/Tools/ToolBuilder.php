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
        return $this->getMessages()->listParticipants()->getUser()->getCurrentUser()->getChannelInfo();
    }

    public function getMessages(): static
    {
        return $this->add(new GetMessages($this->context));
    }

    public function listParticipants(): static
    {
        return $this->add(new ListParticipants($this->context));
    }

    public function getUser(): static
    {
        return $this->add(new GetUser($this->context));
    }

    public function getCurrentUser(): static
    {
        return $this->add(new GetCurrentUser($this->context));
    }

    public function getChannelInfo(): static
    {
        return $this->add(new GetChannelInfo($this->context));
    }

    public function updateAgentStatus(): static
    {
        return $this->add(new UpdateAgentStatus($this->context));
    }

    public function sendMessage(bool $requireApproval = false): static
    {
        return $this->add(new SendMessage($this->context), $requireApproval);
    }

    public function sendEphemeralMessage(bool $requireApproval = false): static
    {
        return $this->add(new SendEphemeralMessage($this->context), $requireApproval);
    }

    /**
     * @param  array<int, string>  $templates
     */
    public function sendTemplateMessage(array $templates = [], bool $requireApproval = false): static
    {
        return $this->add(new SendTemplateMessage($this->context, $templates), $requireApproval);
    }

    public function reactToMessage(bool $requireApproval = false): static
    {
        return $this->add(new ReactToMessage($this->context), $requireApproval);
    }

    public function removeReaction(bool $requireApproval = false): static
    {
        return $this->add(new RemoveReaction($this->context), $requireApproval);
    }

    public function editMessage(bool $requireApproval = false): static
    {
        return $this->add(new EditMessage($this->context), $requireApproval);
    }

    public function deleteMessage(bool $requireApproval = false): static
    {
        return $this->add(new DeleteMessage($this->context), $requireApproval);
    }

    public function subscribeToThread(bool $requireApproval = false): static
    {
        return $this->add(new SubscribeToThread($this->context), $requireApproval);
    }

    public function unsubscribeFromThread(bool $requireApproval = false): static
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
