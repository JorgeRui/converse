<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\SentMessage;

class ApprovalContinuation
{
    /**
     * @param  array<int, string>  $approvalIds
     */
    public function __construct(
        protected string $bot,
        protected string $threadId,
        protected ?string $user,
        protected Message $message,
        protected string $conversationId,
        protected array $approvalIds,
        protected SentMessage $card,
        protected ?AgentParticipant $participant = null,
    ) {}

    public function bot(): string
    {
        return $this->bot;
    }

    public function threadId(): string
    {
        return $this->threadId;
    }

    public function user(): ?string
    {
        return $this->user;
    }

    public function message(): Message
    {
        return $this->message;
    }

    public function conversationId(): string
    {
        return $this->conversationId;
    }

    /**
     * @return array<int, string>
     */
    public function approvalIds(): array
    {
        return $this->approvalIds;
    }

    public function card(): SentMessage
    {
        return $this->card;
    }

    public function participant(): ?AgentParticipant
    {
        return $this->participant;
    }
}
