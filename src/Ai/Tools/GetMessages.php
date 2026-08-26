<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\PaginatesMessages;

class GetMessages implements Tool
{
    use PaginatesMessages;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Get the conversation history for the active thread, newest first, paging older messages with next_before_message_id. Pass scope "channel" to read top-level channel messages instead of thread replies. Always scoped to the active thread and channel; another one cannot be targeted.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();

        $messages = $request->string('scope')->value() === 'channel'
            ? $thread->channel()->messages()
            : $thread->messages();

        return $this->page($messages, $request);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->pageSchema($schema),
            'scope' => $schema->string()->enum(['thread', 'channel'])->description('Where to read from: "thread" (default) for the active thread, "channel" for top-level channel messages.'),
        ];
    }
}
