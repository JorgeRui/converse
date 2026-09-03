<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

interface SupportsCreateAttachments extends Driver
{
    public function createAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage;
}
