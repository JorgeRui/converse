<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\ValueObjects\SentMessage;

readonly class ApprovalContinuation
{
    /**
     * @param  array<int, string>  $approvalIds
     */
    public function __construct(
        public string $bot,
        public string $threadId,
        public string $author,
        public Message $message,
        public string $conversationId,
        public array $approvalIds,
        public SentMessage $card,
        public ?AgentParticipant $participant = null,
    ) {}

    public function participant(): ?AgentParticipant
    {
        return $this->participant ?? null;
    }
}
