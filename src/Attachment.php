<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonSerializable;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;

/** @implements Arrayable<string, mixed> */
final class Attachment implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, string>  $source
     */
    protected function __construct(
        public AttachmentType $type,
        public ?string $name = null,
        public ?string $mimeType = null,
        public ?int $size = null,
        public ?int $width = null,
        public ?int $height = null,
        protected array $source = [],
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
            ['driver' => 'connection', 'connection' => $connection, 'reference' => $reference],
        );
    }

    public static function fromStorage(string $path, ?string $disk = null): self
    {
        $mimeType = self::guessMimeType($path);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            basename($path),
            $mimeType,
            source: ['driver' => 'disk', 'disk' => (string) $disk, 'path' => $path],
        );
    }

    public static function fromPath(string $path): self
    {
        $mimeType = self::guessMimeType($path);

        return new self(
            AttachmentType::fromMimeType($mimeType),
            basename($path),
            $mimeType,
            source: ['driver' => 'path', 'path' => $path],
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
            source: ['driver' => 'content', 'contents' => $contents],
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
            source: ['driver' => 'url', 'url' => $url],
        );
    }

    public function as(AttachmentType $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function contents(): string
    {
        return match ($this->source['driver'] ?? '') {
            'content' => $this->source['contents'],
            'path' => self::read($this->source['path']),
            'disk' => (string) Storage::disk($this->source['disk'] ?: null)->get($this->source['path']),
            'url' => $this->fetch($this->source['url']),
            'connection' => $this->fetchFromConnection(),
            default => throw new RuntimeException('This attachment has no resolvable source.'),
        };
    }

    public function store(string $directory = '', ?string $disk = null): string
    {
        $path = Str::ltrim(Str::finish($directory, '/'), '/').Str::random(40).$this->extension();

        Storage::disk($disk)->put($path, $this->contents());

        return $path;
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

    protected function fetchFromConnection(): string
    {
        $connection = $this->source['connection'];

        $driver = Container::getInstance()->make(BotRegistrar::class)->connection($connection);

        if (! $driver instanceof SupportsAttachments) {
            throw new RuntimeException("The [{$connection}] connection does not support attachments.");
        }

        ['url' => $url, 'headers' => $headers] = $driver->attachment($this->source['reference']);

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
