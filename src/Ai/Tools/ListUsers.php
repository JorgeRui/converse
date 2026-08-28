<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\ValueObjects\User;

#[Strict]
class ListUsers implements Tool
{
    use InteractsWithAgentContext;

    public function description(): string
    {
        return 'List the non-bot users observed in the active thread, completing available details from their platform profiles. This is who has spoken here, not the full channel roster. Use [GetUser] for one user in more detail. Always scoped to the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context()->thread();

        return json_encode(array_map(function (User $user) use ($thread): array {
            $user = $thread->userInfo($user) ?? $user;

            return [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'is_bot' => $user->isBot,
            ];
        }, $thread->users()), JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
