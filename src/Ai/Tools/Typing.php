<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;

class Typing implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Show a typing indicator or status in the active thread.';
    }

    public function handle(Request $request): string
    {
        $this->context->thread()->typing($request->has('status') ? (string) $request->string('status') : null);

        return 'Typing indicator updated.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('An optional short status describing the current work.'),
        ];
    }
}
