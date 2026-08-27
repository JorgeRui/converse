<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\ResolvesAgentContext;
use Laravel\Converse\ValueObjects\Author;

class GetSender implements Tool
{
    use ResolvesAgentContext;

    public function description(): string
    {
        return 'Get the profile of the user whose message is driving the current turn. Completes available details from the platform profile. Use the Participants tool for the other participants of the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();
        $author = $thread->author;

        if (! $author instanceof Author) {
            return 'The active thread has no known sender.';
        }

        $author = $thread->userInfo($author) ?? $author;

        return json_encode([
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'is_bot' => $author->isBot,
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
