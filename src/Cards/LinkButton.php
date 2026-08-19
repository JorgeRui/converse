<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class LinkButton implements ActionElement
{
    public ?string $url = null;

    public function __construct(public string $label)
    {
        $this->validate();
    }

    public static function make(string $label): static
    {
        return new static($label);
    }

    public function url(string $url): static
    {
        $this->url = $url;
        $this->validate();

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->url === null ? $this->label : "{$this->label}: {$this->url}";
    }

    public function validate(): void
    {
        if ($this->label === '') {
            throw new InvalidArgumentException('A portable link button label must not be empty.');
        }

        if ($this->url !== null && ! str_starts_with($this->url, 'https://') && ! str_starts_with($this->url, 'http://')) {
            throw new InvalidArgumentException('A portable link button URL must be an absolute HTTP URL.');
        }
    }
}
