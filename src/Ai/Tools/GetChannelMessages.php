<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\PaginatesMessages;

class GetChannelMessages implements Tool
{
    use PaginatesMessages;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Read top-level messages in the active channel, newest first, paging with next_before_message_id. Thread replies are excluded; use getThreadMessages for the active thread. Always scoped to the active channel.';
    }

    public function handle(Request $request): string
    {
        return $this->page($this->context->thread()->channel()->messages(), $request);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->pageSchema($schema);
    }
}
