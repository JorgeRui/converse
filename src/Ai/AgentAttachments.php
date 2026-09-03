<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Support\Collection;
use Laravel\Ai\Files\Audio;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\Video;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;

class AgentAttachments
{
    /**
     * @param  Collection<int, Message>  $messages
     * @return array<int, File>
     */
    public static function for(Collection $messages): array
    {
        return $messages
            ->flatMap(fn (Message $message): array => $message->attachments())
            ->filter(fn (Attachment $attachment): bool => $attachment->isStored())
            ->take(max(0, (int) config('converse.attachments.max_files')))
            ->map(static::file(...))
            ->values()
            ->all();
    }

    protected static function file(Attachment $attachment): File
    {
        return (match ($attachment->type()) {
            AttachmentType::Image => Image::fromStorage((string) $attachment->path(), $attachment->disk()),
            AttachmentType::Video => Video::fromStorage((string) $attachment->path(), $attachment->disk()),
            AttachmentType::Audio => Audio::fromStorage((string) $attachment->path(), $attachment->disk()),
            AttachmentType::Document => Document::fromStorage((string) $attachment->path(), $attachment->disk()),
        })->as($attachment->label())->withMimeType($attachment->mediaType());
    }
}
