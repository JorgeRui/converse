<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonSerializable;
use Laravel\Converse\Contracts\Drivers\ResolvesAttachments;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/** @implements Arrayable<string, mixed> */
class Attachment implements Arrayable, JsonSerializable
{
    protected function __construct(
        public AttachmentType $type,
        public ?string $name = null,
        public ?string $mimeType = null,
        public ?int $size = null,
        public ?int $width = null,
        public ?int $height = null,
        protected AttachmentSource $source = new AttachmentSource('', ''),
    ) {}

    public static function fromConnection(
        string $connection,
        string $reference,
        ?string $name = null,
        ?string $mimeType = null,
        ?int $size = null,
        ?int $width = null,
        ?int $height = null,
        ?AttachmentType $type = null,
    ): self {
        $mimeType ??= self::guessMimeType($name);

        return new self(
            $type ?? AttachmentType::fromMimeType($mimeType),
            $name,
            $mimeType,
            $size,
            $width,
            $height,
            new AttachmentSource('connection', $reference, $connection),
        );
    }

    public static function fromStorage(string $path, ?string $disk = null): self
    {
        $mimeType = self::guessMimeType($path);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            basename($path),
            $mimeType,
            source: new AttachmentSource('disk', $path, $disk),
        );
    }

    public static function fromPath(string $path): self
    {
        $mimeType = self::guessMimeType($path);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            basename($path),
            $mimeType,
            source: new AttachmentSource('path', $path),
        );
    }

    public static function fromContent(string $contents, string $name, ?string $mimeType = null): self
    {
        $mimeType ??= self::guessMimeType($name);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            $name,
            $mimeType,
            strlen($contents),
            source: new AttachmentSource('content', $contents),
        );
    }

    public static function fromUrl(string $url, ?string $name = null, ?string $mimeType = null): self
    {
        $name ??= basename((string) parse_url($url, PHP_URL_PATH)) ?: null;
        $mimeType ??= self::guessMimeType($name);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            $name,
            $mimeType,
            source: new AttachmentSource('url', $url),
        );
    }

    public function as(AttachmentType $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function contents(): string
    {
        return match ($this->source->type) {
            'content' => $this->source->value,
            'path' => self::read($this->source->value),
            'disk' => (string) Storage::disk($this->source->context)->get($this->source->value),
            'url' => $this->fetch($this->source->value),
            'connection' => $this->fetchFromConnection(),
            default => throw new RuntimeException('This attachment has no resolvable source.'),
        };
    }

    public function store(string $directory = '', ?string $disk = null): string
    {
        $path = $this->storagePath($directory);

        Storage::disk($disk)->put($path, $this->contents());

        return $path;
    }

    public function storeOn(FilesystemFactory $filesystem, ?string $disk = null, string $directory = ''): self
    {
        if ($this->source->type === 'disk') {
            return $this;
        }

        $disk ??= (string) config('filesystems.default');

        try {
            $path = $this->storagePath($directory);

            $filesystem->disk($disk)->put($path, $this->contents());

            $this->source = new AttachmentSource('disk', $path, $disk);
        } catch (Throwable $throwable) {
            report($throwable);
        }

        return $this;
    }

    protected function storagePath(string $directory): string
    {
        return Str::ltrim(Str::finish($directory, '/'), '/').Str::random(40).$this->extension();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'name' => $this->name,
            'mime_type' => $this->mimeType,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function toStoredArray(): array
    {
        return [
            ...$this->toArray(),
            'source' => $this->source->type === 'content' ? ['type' => 'content'] : [
                'type' => $this->source->type,
                'value' => $this->source->value,
                'context' => $this->source->context,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStoredArray(array $data): self
    {
        return new self(
            AttachmentType::from((string) Arr::get($data, 'type', AttachmentType::File->value)),
            Arr::get($data, 'name'),
            Arr::get($data, 'mime_type'),
            Arr::get($data, 'size'),
            Arr::get($data, 'width'),
            Arr::get($data, 'height'),
            new AttachmentSource(
                (string) Arr::get($data, 'source.type', ''),
                (string) Arr::get($data, 'source.value', ''),
                Arr::get($data, 'source.context'),
            ),
        );
    }

    protected function fetchFromConnection(): string
    {
        $connection = $this->source->context ?? '';

        $driver = Container::getInstance()->make(BotRegistrar::class)->connection($connection);

        if (! $driver instanceof ResolvesAttachments) {
            throw new RuntimeException("The [{$connection}] connection cannot resolve attachments.");
        }

        ['url' => $url, 'headers' => $headers] = $driver->attachment($this->source->value);

        return $this->fetch($url, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function fetch(string $url, array $headers = []): string
    {
        return $this->limited(
            Http::withHeaders($headers)
                ->timeout((int) config('converse.attachments.timeout'))
                ->withOptions(['stream' => true])
                ->get($url)
                ->throw()
                ->toPsrResponse()
                ->getBody(),
        );
    }

    protected function limited(StreamInterface $body): string
    {
        $max = (int) config('converse.attachments.max_size');
        $contents = '';

        while (! $body->eof()) {
            $contents .= $body->read(8192);

            if ($max > 0 && strlen($contents) > $max) {
                throw new RuntimeException("Attachment [{$this->name}] exceeds the maximum size of {$max} bytes.");
            }
        }

        return $contents;
    }

    protected function extension(): string
    {
        $extension = pathinfo((string) $this->name, PATHINFO_EXTENSION);

        if ($extension === '' && $this->mimeType !== null) {
            $extension = (string) (MimeTypes::getDefault()->getExtensions($this->mimeType)[0] ?? '');
        }

        return $extension === '' ? '' : '.'.$extension;
    }

    protected static function guessMimeType(?string $name): ?string
    {
        $extension = pathinfo((string) $name, PATHINFO_EXTENSION);

        if ($extension === '') {
            return null;
        }

        $candidates = MimeTypes::getDefault()->getMimeTypes($extension);
        $subtype = Str::after((string) ($candidates[0] ?? ''), '/');

        $media = collect($candidates)->first(
            fn (string $mimeType): bool => in_array($mimeType, ["video/{$subtype}", "audio/{$subtype}"], true),
        );

        return $media ?? ($candidates[0] ?? null);
    }

    protected static function read(string $path): string
    {
        $contents = @file_get_contents($path);

        return $contents === false
            ? throw new RuntimeException("Unable to read the attachment at [{$path}].")
            : $contents;
    }
}
