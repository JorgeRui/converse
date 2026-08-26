<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\ValueObjects\Author;

class ListParticipants implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'List the non-bot participants observed in the active thread. Always scoped to the active thread.';
    }

    public function handle(Request $request): string
    {
        return json_encode(array_map(fn (Author $author): array => [
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'is_bot' => $author->isBot,
        ], $this->context->thread()->participants()), JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
