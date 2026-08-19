<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;

class Unsubscribe implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Unsubscribe the bot from future messages in the active thread.';
    }

    public function handle(Request $request): string
    {
        $this->context->thread()->unsubscribe();

        return 'Unsubscribed from the active thread.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
