<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\ValueObjects\User;

#[Strict]
class GetUser implements Tool
{
    use InteractsWithAgentContext;

    public function description(): string
    {
        return 'Get the profile of a user, completing available details from their platform profile. Omit user_id for the sender whose message is driving the current turn. Use [ListUsers] for everyone seen in the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context()->thread();
        $id = $request->string('user_id')->value();

        if ($id !== '') {
            if (! $thread->supports(Capability::GetUser)) {
                return 'The active platform does not support looking up user profiles.';
            }

            $user = $thread->userInfo($id);

            return $user instanceof User
                ? $this->profile($user)
                : "No profile is available for user [{$id}] on the [{$thread->platform()}] platform.";
        }

        $user = $thread->user;

        if (! $user instanceof User) {
            return 'The active thread has no known sender.';
        }

        return $this->profile($thread->userInfo($user) ?? $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->string()->description('The ID of a user, taken from a [ListUsers] or [ListMessages] result. Never invent an ID. Pass null for the sender of the message driving this turn.')->nullable()->required(),
        ];
    }

    protected function profile(User $user): string
    {
        return json_encode([
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'is_bot' => $user->isBot,
        ], JSON_THROW_ON_ERROR);
    }
}
