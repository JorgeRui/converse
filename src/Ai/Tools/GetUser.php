<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\DescribesUsers;
use Laravel\Converse\ValueObjects\Author;

class GetUser implements Tool
{
    use DescribesUsers;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Look up the profile of the user whose message is driving the current turn, including the application user they resolve to. Falls back to the platform profile when no application user is resolved. Use the Participants tool for the other participants of the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();
        $author = $thread->author;

        if (! $author instanceof Author) {
            return 'The active thread has no known sender.';
        }

        return json_encode($this->describeUser($thread, $author), JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
