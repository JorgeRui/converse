<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;

class GetUser implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Look up the profile of a participant of the active thread by their ID, including the application user they resolve to. Only participants of the active thread can be looked up; use the Participants tool to discover their IDs.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();
        $id = (string) $request->string('user_id');

        $author = array_values(array_filter(
            $thread->participants(),
            fn (Author $participant): bool => $participant->id === $id,
        ))[0] ?? null;

        if ($author === null) {
            return 'No participant with that ID has been seen in the active thread.';
        }

        $user = Converse::resolveUser($author, $thread->connection());

        return json_encode([
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'email' => $author->email,
            'is_bot' => $author->isBot,
            'application_user_id' => $user?->getAuthIdentifier(),
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->string()->description('The platform ID of a participant of the active thread, taken from a Participants tool result. Never invent an ID.')->required(),
        ];
    }
}
