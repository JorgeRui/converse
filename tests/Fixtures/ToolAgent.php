<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Tools\ToolNameResolver;

class ToolAgent extends MemoryAgent implements HasTools
{
    use Promptable;

    /** @var array<int, class-string<Tool>> */
    public static array $declared = [];

    /** @var array<int, string> */
    public static array $resolved = [];

    public static ?self $ran = null;

    /**
     * @return iterable<int, Tool>
     */
    public function tools(): iterable
    {
        return array_map(static fn (string $tool): Tool => new $tool, static::$declared);
    }

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        static::$ran = $this;

        static::$resolved = array_map(
            ToolNameResolver::resolve(...),
            $this->resolveAgentTools() ?? [...$this->tools()],
        );

        return parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}
