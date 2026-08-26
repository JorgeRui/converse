<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\PaginatesMessages;

class GetThreadMessages implements Tool
{
    use PaginatesMessages;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Get the conversation history for the active thread. Use this to read earlier messages, recover prior context, or answer questions about what was said in this thread. Returns newest messages first; page through older messages with next_before_message_id. Cannot access another thread or channel.';
    }

    public function handle(Request $request): string
    {
        return $this->page($this->context->thread()->messages(), $request);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->pageSchema($schema);
    }
}
