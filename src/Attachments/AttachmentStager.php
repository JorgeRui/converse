<?php

declare(strict_types=1);

namespace Laravel\Converse\Attachments;

use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\ValueObjects\Attachment;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

class AttachmentStager
{
    protected const int MAX_NAME_LENGTH = 255;

    protected const string MIME_FILE = 'mime';

    public function stage(Driver $driver, Message $message, ?float $deadline = null): void
    {
        if (! $message->hasAttachments()) {
            return;
        }

        if (! $driver instanceof SupportsGetAttachments) {
            $message->withAttachments([]);

            return;
        }

        $policy = UploadPolicy::fromConfig();
        $deadline ??= microtime(true) + max(1.0, (float) config('converse.processing.timeout') / 2);
        $staged = [];
        $unavailable = [];

        foreach ($message->attachments as $attachment) {
            if (count($staged) >= $policy->maxFiles) {
                $unavailable[] = $this->rejected($attachment, 'too many files on one message');

                continue;
            }

            if (microtime(true) >= $deadline) {
                $unavailable[] = $this->failed($attachment, new AttachmentException('The staging time budget was exhausted.'));

                continue;
            }

            try {
                $stored = $this->store($driver, $attachment, $policy, $this->timeout($deadline));
            } catch (AttachmentTooLargeException) {
                $unavailable[] = $this->rejected($attachment, 'the file is too large');

                continue;
            } catch (Throwable $throwable) {
                $unavailable[] = $this->failed($attachment, $throwable);

                continue;
            }

            $stored->isStored() ? $staged[] = $stored : $unavailable[] = $stored;
        }

        $message->withAttachments($staged, $unavailable);
    }

    protected function store(Driver&SupportsGetAttachments $driver, Attachment $attachment, UploadPolicy $policy, int $timeout): Attachment
    {
        if (! $policy->allows($attachment->mimeType)) {
            return $this->rejected($attachment, $this->unsupported($attachment));
        }

        if ($attachment->size !== null && ! $policy->permits($attachment->size)) {
            return $this->rejected($attachment, 'the file is too large');
        }

        $disk = Attachment::disk();

        if (! $this->privateDisk($disk)) {
            return $this->failed($attachment, new AttachmentException("The [{$disk}] attachment disk is publicly reachable."));
        }

        $directory = $this->directory($driver, $attachment);
        $existing = $this->existing($disk, $directory);

        if ($existing !== null) {
            return $this->reused($attachment, $disk, $existing['path'], $existing['mimeType'], $policy);
        }

        $contents = $driver->download($attachment, $policy->maxBytes, $timeout);

        if (! $policy->permits(strlen($contents))) {
            return $this->rejected($attachment, 'the file is too large');
        }

        $mimeType = (string) new finfo(FILEINFO_MIME_TYPE)->buffer($contents);

        if (! $policy->allows($mimeType)) {
            return $this->rejected($attachment, $this->unsupported($attachment));
        }

        $path = $directory.'/file.'.$this->extension($mimeType);

        Storage::disk($disk)->put($path, $contents, 'private');
        Storage::disk($disk)->put($directory.'/'.self::MIME_FILE, $mimeType, 'private');

        return $this->staged($attachment, $disk, $path, $mimeType, strlen($contents));
    }

    /** @return array{path: string, mimeType: string}|null */
    protected function existing(string $disk, string $directory): ?array
    {
        $path = collect(Storage::disk($disk)->files($directory))
            ->first(fn (string $file): bool => basename($file) !== self::MIME_FILE);

        if ($path === null) {
            return null;
        }

        $mimeType = trim((string) rescue(fn (): ?string => Storage::disk($disk)->get($directory.'/'.self::MIME_FILE), null, false));

        return $mimeType === '' ? null : ['path' => $path, 'mimeType' => $mimeType];
    }

    protected function reused(Attachment $attachment, string $disk, string $path, string $mimeType, UploadPolicy $policy): Attachment
    {
        $size = rescue(fn (): int => Storage::disk($disk)->size($path), null, false);

        if (! $policy->allows($mimeType) || ($size !== null && ! $policy->permits($size))) {
            return $this->rejected($attachment, $this->unsupported($attachment));
        }

        return $this->staged($attachment, $disk, $path, $mimeType, $size);
    }

    protected function timeout(float $deadline): int
    {
        return max(1, min(
            (int) config('converse.attachments.timeout'),
            (int) ceil($deadline - microtime(true)),
        ));
    }

    protected function privateDisk(string $disk): bool
    {
        $config = (array) config("filesystems.disks.{$disk}");

        return ($config['visibility'] ?? null) !== 'public'
            && (($config['driver'] ?? null) !== 'local' || ! isset($config['url']));
    }

    protected function staged(Attachment $attachment, string $disk, string $path, string $mimeType, ?int $size): Attachment
    {
        return new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $this->name($attachment),
            size: $size ?? rescue(fn (): int => Storage::disk($disk)->size($path), null, false),
            id: $attachment->id,
            disk: $disk,
            path: $path,
        );
    }

    protected function directory(Driver $driver, Attachment $attachment): string
    {
        $reference = $attachment->id ?? $attachment->url ?? Str::random(40);

        return implode('/', [
            trim(config()->string('converse.attachments.path'), '/'),
            Str::slug($driver->connection()) ?: 'connection',
            substr(hash('sha256', $driver->connection().'|'.$reference), 0, 32),
        ]);
    }

    protected function name(Attachment $attachment): ?string
    {
        if ($attachment->name === null) {
            return null;
        }

        $name = Str::limit(trim(basename((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $attachment->name))), self::MAX_NAME_LENGTH, '');

        return $name === '' ? null : $name;
    }

    protected function extension(string $mimeType): string
    {
        return MimeTypes::getDefault()->getExtensions($mimeType)[0]
            ?? ((string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::after($mimeType, '/'))) ?: 'bin');
    }

    protected function rejected(Attachment $attachment, string $summary): Attachment
    {
        $attachment->unavailable = $summary;

        return $attachment;
    }

    protected function failed(Attachment $attachment, Throwable $throwable): Attachment
    {
        report($throwable);

        return $this->rejected($attachment, 'it could not be read');
    }

    protected function unsupported(Attachment $attachment): string
    {
        return "this bot cannot read {$attachment->type->value} files";
    }
}
