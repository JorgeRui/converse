<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;

class CreateAttachmentAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $driver = $this->driverFor($thread, SupportsCreateAttachments::class, Capability::CreateAttachment);

        $sent = $this->context->for($thread, fn (): SentMessage => $driver->sendAttachment($thread->threadId(), $attachment, $caption));

        $this->conversations->storeBotMessage($thread->bot(), $sent, $this->textFor($caption ?? $attachment->label()), [], [$attachment]);

        return $sent;
    }
}
