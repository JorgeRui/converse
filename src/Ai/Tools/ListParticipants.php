<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\DescribesUsers;
use Laravel\Converse\Ai\Tools\Concerns\ResolvesAgentContext;
use Laravel\Converse\ValueObjects\Author;

class ListParticipants implements Tool
{
    use DescribesUsers;
    use ResolvesAgentContext;

    public function description(): string
    {
        return 'List the non-bot participants observed in the active thread, each including the application user they resolve to. Always scoped to the active thread.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();

        return json_encode(array_map(
            fn (Author $author): array => $this->describeUser($thread, $author),
            $thread->participants(),
        ), JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
