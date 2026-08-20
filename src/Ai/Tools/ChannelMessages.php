<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\LazyCollection;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\BotEvents\Message;

class ChannelMessages implements Tool
{
    protected const int LIMIT = 50;

    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Read top-level messages from the active channel.';
    }

    public function handle(Request $request): string
    {
        return LazyCollection::make($this->context->thread()->channel()->messages())
            ->take(self::LIMIT)
            ->map(fn (Message $message): array => [
                'id' => $message->id,
                'text' => $message->text,
                'author' => $message->author->name ?? $message->author->username ?? $message->author->id,
                'is_bot' => $message->author->isBot,
            ])
            ->toJson();
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
