<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\ValueObjects\ChannelInfo as Info;

#[Strict]
class GetChannel implements Tool
{
    use InteractsWithAgentContext;

    public function description(): string
    {
        return 'Get metadata for the active channel: the platform it belongs to, its id, name, member count, and whether it is a direct message. Name and member count are unavailable on some platforms.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context()->thread();
        $info = $thread->channel()->info();

        return json_encode([
            'platform' => $thread->platform(),
            ...$info instanceof Info ? [
                'id' => $info->id,
                'name' => $info->name,
                'is_direct_message' => $info->isDirectMessage,
                'member_count' => $info->memberCount,
            ] : [
                'id' => $thread->threadId->channel,
                'is_direct_message' => $thread->isDirectMessage(),
            ],
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
