<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

interface SupportsAttachments extends Driver
{
    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage;

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array;
}
