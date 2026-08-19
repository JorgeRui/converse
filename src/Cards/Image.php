<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Image implements CardElement
{
    public function __construct(public string $url, public ?string $alt = null)
    {
        $this->validate();
    }

    public static function make(string $url, ?string $alt = null): static
    {
        return new static($url, $alt);
    }

    public function fallbackText(): string
    {
        return $this->alt ?? $this->url;
    }

    public function validate(): void
    {
        if (! str_starts_with($this->url, 'https://') && ! str_starts_with($this->url, 'http://')) {
            throw new InvalidArgumentException('A portable card image URL must be an absolute HTTP URL.');
        }

        if ($this->alt === '') {
            throw new InvalidArgumentException('Portable card image alt text must not be empty.');
        }
    }
}
