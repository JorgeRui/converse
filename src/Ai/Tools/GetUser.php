<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\ResolvesAgentContext;
use Laravel\Converse\ValueObjects\Author;

class GetUser implements Tool
{
    use ResolvesAgentContext;

    public function description(): string
    {
        return 'Get the profile of a user, completing available details from their platform profile. Omit user_id for the sender whose message is driving the current turn. Use [ListUsers] for everyone seen in the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context()->thread();
        $id = (string) $request->string('user_id');

        if ($id !== '') {
            $user = $thread->userInfo($id);

            return $user instanceof Author
                ? $this->profile($user)
                : "No profile is available for user [{$id}] on the [{$thread->platform()}] platform.";
        }

        $author = $thread->author;

        if (! $author instanceof Author) {
            return 'The active thread has no known sender.';
        }

        return $this->profile($thread->userInfo($author) ?? $author);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->string()->description('The ID of a user, taken from a [ListUsers] or [ListMessages] result. Never invent an ID. Omit it for the sender of the message driving this turn.'),
        ];
    }

    protected function profile(Author $author): string
    {
        return json_encode([
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'is_bot' => $author->isBot,
        ], JSON_THROW_ON_ERROR);
    }
}
