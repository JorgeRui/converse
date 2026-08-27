<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithMessagePages;

class ListMessages implements Tool
{
    use InteractsWithAgentContext;
    use InteractsWithMessagePages;

    public function description(): string
    {
        return 'List the message history of the active thread, newest first. Always call this before answering when the request references earlier messages or context you do not already have — summaries, follow-ups, "what did X say", or any prompt that reads like a reply. Page older messages with next_before_message_id. Pass scope "channel" to read top-level channel messages instead of thread replies. Always scoped to the active thread and channel; another one cannot be targeted.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context()->thread();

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
