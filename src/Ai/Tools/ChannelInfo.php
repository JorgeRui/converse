<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;

class ChannelInfo implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Get metadata for the active channel: the platform it belongs to, its id, name, member count, and whether it is a direct message. Name and member count are unavailable on some platforms.';
    }

    public function handle(Request $request): string
    {
        $thread = $this->context->thread();
        $info = $thread->channel()->info();

        return json_encode([
            'platform' => $thread->platform(),
            ...! $info instanceof \Laravel\Converse\ValueObjects\ChannelInfo ? [
                'id' => $thread->threadId->channel,
                'is_direct_message' => $thread->isDirectMessage(),
            ] : [
                'id' => $info->id,
                'name' => $info->name,
                'is_direct_message' => $info->isDirectMessage,
                'member_count' => $info->memberCount,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
