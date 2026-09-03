<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Attachment;

class ListAttachmentsAction extends Action
{
    public function __construct(protected ConversationStore $conversations) {}

    /**
     * @return array<int, Attachment>
     */
    public function handle(Thread $thread, ?int $limit = null): array
    {
        return collect($this->conversations->messages($thread->threadId(), $thread->bot(), $limit ?? SupportsListMessages::MAX_MESSAGES))
            ->flatMap(fn (Message $message): array => $message->attachments)
            ->filter(fn (Attachment $attachment): bool => $attachment->isStored())
            ->unique(fn (Attachment $attachment): string => (string) $attachment->path)
            ->values()
            ->all();
    }
}
