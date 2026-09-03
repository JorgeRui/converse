<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use BadMethodCallException;
use Illuminate\Broadcasting\Channel;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\QueuedAgentResponse;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Converse\Facades\Converse;

class MemoryAgent implements Agent, RemembersConversationsContract
{
    use RemembersConversations {
        continue as rememberConversation;
        forParticipant as rememberParticipant;
    }

    public static int $started = 0;

    /** @var array<int, string> */
    public static array $continued = [];

    /** @var array<int, object|null> */
    public static array $participants = [];

    /** @var array<int, string> */
    public static array $prompts = [];

    /** @var array<int, array<int, string>> */
    public static array $tools = [];

    /** @var array<int, array<int, mixed>> */
    public static array $attachments = [];

    public function instructions(): string
    {
        return 'Remember the conversation.';
    }

    public function forParticipant(object $participant): static
    {
        static::$started++;
        static::$participants[] = $participant;

        return $this->rememberParticipant($participant);
    }

    public function continue(string $conversationId, ?object $as = null): static
    {
        static::$continued[] = $conversationId;
        static::$participants[] = $as;

        return $this->rememberConversation($conversationId, $as);
    }

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        static::$attachments[] = $attachments;

        if (is_string($prompt)) {
            static::$prompts[] = $prompt;
        }

        static::$tools[] = Converse::tools()->threadContext()
            ->map(fn (object $tool): string => class_basename($tool))
            ->all();

        return new StreamableAgentResponse('test', function () {
            yield new TextDelta('delta', 'message', 'Remembered', time());
        }, new Meta)->withinConversation($this->currentConversation() ?? 'conversation-one', $this->conversationParticipant());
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
