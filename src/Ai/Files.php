<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Ai\Files\Audio;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\File;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\Video;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;

class Files
{
    /**
     * @param  array<int, Attachment>  $attachments
     * @return array<int, File>
     */
    public static function from(array $attachments): array
    {
        return array_map(static::convert(...), array_values($attachments));
    }

    protected static function convert(Attachment $attachment): File
    {
        $base64 = base64_encode($attachment->contents());

        $file = match ($attachment->type) {
            AttachmentType::Image => Image::fromBase64($base64, $attachment->mimeType),
            AttachmentType::Audio => Audio::fromBase64($base64, $attachment->mimeType),
            AttachmentType::Video => Video::fromBase64($base64, $attachment->mimeType),
            AttachmentType::File => Document::fromBase64($base64, $attachment->mimeType),
        };

        return $file->as($attachment->name);
    }
}
