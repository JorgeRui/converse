<?php

declare(strict_types=1);

namespace Laravel\Converse\Attachments;

use Illuminate\Support\Str;

class UploadPolicy
{
    /**
     * @param  array<int, string>  $mimeTypes
     */
    public function __construct(
        public int $maxBytes,
        public int $maxFiles,
        public array $mimeTypes,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            maxBytes: max(0, (int) config('converse.attachments.max_bytes')),
            maxFiles: max(0, (int) config('converse.attachments.max_files')),
            mimeTypes: array_values(array_filter(
                (array) config('converse.attachments.mime_types', []),
                is_string(...),
            )),
        );
    }

    public function disabled(): bool
    {
        return $this->maxBytes === 0 || $this->maxFiles === 0 || $this->mimeTypes === [];
    }

    public function allows(?string $mimeType): bool
    {
        if ($this->disabled() || $mimeType === null || $mimeType === '') {
            return false;
        }

        $mimeType = Str::lower(Str::before($mimeType, ';'));

        return array_any($this->mimeTypes, fn (string $pattern): bool => Str::is(Str::lower($pattern), $mimeType));
    }

    public function permits(int $bytes): bool
    {
        return $bytes <= $this->maxBytes;
    }
}
