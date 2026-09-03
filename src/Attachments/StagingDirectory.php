<?php

declare(strict_types=1);

namespace Laravel\Converse\Attachments;

use Illuminate\Support\Str;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\ThreadId;

class StagingDirectory
{
    public static function forThread(ThreadId $threadId): string
    {
        return implode('/', [
            trim(config()->string('converse.attachments.path'), '/'),
            Str::slug($threadId->connection) ?: 'connection',
            self::hash($threadId->encode()),
        ]);
    }

    public static function forAttachment(ThreadId $threadId, Attachment $attachment): string
    {
        return self::forThread($threadId).'/'.self::hash($attachment->id ?? $attachment->url ?? Str::random(40));
    }

    private static function hash(string $value): string
    {
        return substr(hash('sha256', $value), 0, 32);
    }
}
