<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsCreateAttachments extends Driver
{
    public function sendAttachment(ThreadId $threadId, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage;
}
