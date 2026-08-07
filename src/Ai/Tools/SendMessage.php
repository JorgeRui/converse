<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;

class SendMessage implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Send a message to the active conversation.';
    }

    public function handle(Request $request): string
    {
        $message = $this->context->conversation()->send((string) $request->string('text'));

        return "Message [{$message->id}] sent.";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('The message text.')->required(),
        ];
    }
}
