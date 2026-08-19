<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class CardLink implements CardElement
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
        if ($this->label === '' || (! str_starts_with($this->url, 'https://') && ! str_starts_with($this->url, 'http://'))) {
            throw new InvalidArgumentException('A portable card link requires a label and an absolute HTTP URL.');
        }
    }
}
