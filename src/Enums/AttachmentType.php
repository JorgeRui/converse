<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

use Illuminate\Support\Str;

enum AttachmentType: string
{
    case File = 'file';

    case Image = 'image';

    case Audio = 'audio';

    case Video = 'video';

    public static function fromMimeType(?string $mimeType): self
    {
        return match (Str::before((string) $mimeType, '/')) {
            'image' => self::Image,
            'audio' => self::Audio,
            'video' => self::Video,
            default => self::File,
        };
    }
}
