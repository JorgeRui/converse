<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\ValueObjects\SentMessage;
use RuntimeException;

class DeleteMessage implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Delete a message this bot posted in the active thread. Deletion cannot be undone, and messages from other authors cannot be deleted.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();

        try {
            $thread->delete(new SentMessage($thread->threadId, (string) $request->string('message_id')));
        } catch (RuntimeException) {
            return 'The active platform does not support deleting messages.';
        }

        return 'Message deleted.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->string()->description('The ID of a message this bot posted in the active thread, taken from a sendMessage or getThreadMessages result. Never invent an ID.')->required(),
        ];
    }
}
