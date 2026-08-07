<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\SentMessage;

class React implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'React to a message in the active conversation.';
    }

    public function handle(Request $request): string
    {
        $conversation = $this->context->conversation();

        if (! $conversation->supportsReactions()) {
            return 'The active platform does not support reactions.';
        }

        $conversation->react(
            new SentMessage($conversation->key, (string) $request->string('message_id')),
            (string) $request->string('emoji'),
        );

        return 'Reaction added.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->string()->description('The message ID in the active conversation.')->required(),
            'emoji' => $schema->string()->description('The emoji to add.')->required(),
        ];
    }
}
