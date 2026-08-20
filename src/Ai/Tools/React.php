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

class React implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'React to a message in the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();

        if (! $thread->supportsReactions()) {
            return 'The active platform does not support reactions.';
        }

        $thread->react(
            new SentMessage($thread->threadId, (string) $request->string('message_id')),
            (string) $request->string('emoji'),
        );

        return 'Reaction added.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->string()->description('The message ID in the active thread.')->required(),
            'emoji' => $schema->string()->description('The emoji to add, as a unicode character or a shortcode name.')->required(),
        ];
    }
}
