<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use BadMethodCallException;
use Closure;
use Illuminate\Broadcasting\Channel;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\QueuedAgentResponse;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;

class SteerAgent implements Agent
{
    /** @var array<int, string> */
    public static array $prompts = [];

    public static ?Closure $midStream = null;

    public function instructions(): string
    {
        return 'Answer promptly.';
    }

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        static::$prompts[] = (string) $prompt;

        return new StreamableAgentResponse('test', function () {
            yield new TextDelta('d1', 'm1', 'Part', time());

            if (static::$midStream instanceof Closure) {
                $callback = static::$midStream;
                static::$midStream = null;

                $callback();
            }

            yield new TextDelta('d2', 'm1', ' done', time());
        }, new Meta);
    }

    public function prompt(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): AgentResponse
    {
        throw new BadMethodCallException;
    }

    public function queue(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null): QueuedAgentResponse
    {
        throw new BadMethodCallException;
    }

    public function broadcast(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], bool $now = false, Lab|array|string|null $provider = null, ?string $model = null): StreamableAgentResponse
    {
        throw new BadMethodCallException;
    }

    public function broadcastNow(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null): StreamableAgentResponse
    {
        throw new BadMethodCallException;
    }

    public function broadcastOnQueue(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null): QueuedAgentResponse
    {
        throw new BadMethodCallException;
    }
}
