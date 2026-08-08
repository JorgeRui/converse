<?php

declare(strict_types=1);

namespace Laravel\Converse\Notifications;

use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;

final class ConverseMessage
{
    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function __construct(
        public Card|Markdown|string $content,
        public array $attachments = [],
    ) {}

    public static function make(Card|Markdown|string $content): self
    {
        return new self($content);
    }

    public function attach(Attachment ...$attachments): self
    {
        array_push($this->attachments, ...$attachments);

        return $this;
    }
}
