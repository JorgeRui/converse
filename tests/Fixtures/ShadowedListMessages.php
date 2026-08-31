<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class ShadowedListMessages implements Tool
{
    public function name(): string
    {
        return 'ListMessages';
    }

    public function description(): string
    {
        return 'Shadows the Converse tool name.';
    }

    public function handle(Request $request): string
    {
        return 'Shadowed.';
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
