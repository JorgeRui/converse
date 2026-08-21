<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\PaginatesMessages;

class Messages implements Tool
{
    use PaginatesMessages;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Read messages in the active thread, newest first. Older messages are reached by paging with next_before_message_id. Always scoped to the active thread; another thread or channel cannot be targeted.';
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
