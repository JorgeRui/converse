<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;

class UpdateAgentStatus implements Tool
{
    public function __construct(protected AgentContext $context) {}

    public function description(): string
    {
        return 'Show a typing indicator in the active thread. Converse already keeps the indicator alive for the whole run, so use this only to describe the current step.';
    }

    public function handle(Request $request): string
    {
        $this->context->thread()->typing($request->has('status') ? (string) $request->string('status') : null);

        return 'Typing indicator updated.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('A short status describing the current step, a few words at most. Omit for a plain typing indicator.'),
        ];
    }
}
