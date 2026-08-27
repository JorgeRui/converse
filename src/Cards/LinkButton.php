<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class LinkButton implements ActionElement
{
    public function __construct(public string $label, public string $url)
    {
        $this->validate();
    }

    public static function make(string $label, string $url): static
    {
        return new static($label, $url);
    }

    public function fallbackText(): string
    {
        return "{$this->label}: {$this->url}";
    }

    public function validate(): void
    {
        if ($this->label === '') {
            throw new InvalidArgumentException('A portable link button label must not be empty.');
        }

        if (! str_starts_with($this->url, 'https://') && ! str_starts_with($this->url, 'http://')) {
            throw new InvalidArgumentException('A portable link button URL must be an absolute HTTP URL.');
        }
    }
}
