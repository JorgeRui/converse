<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Support\Collection;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Override;

class ApprovalAgent extends MemoryAgent
{
    #[Override]
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        $events = $prompt instanceof Decisions
            ? [new TextDelta('delta', 'message', 'Deployment deleted.', time())]
            : [new ToolApprovalRequest(
                'approval',
                new Collection([new PendingApproval('tool-1', 'deleteDeployment', [])]),
                time(),
            )];

        return new StreamableAgentResponse('test', function () use ($events) {
            yield from $events;
        }, new Meta)->withinConversation($this->currentConversation() ?? 'approval-conversation', $this->conversationParticipant());
    }
}
