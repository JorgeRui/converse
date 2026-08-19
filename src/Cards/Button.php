<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Button implements ActionElement
{
    public string $label;

    public ?string $value = null;

    public ?string $url = null;

    public ?string $callbackUrl = null;

    public string $style = 'default';

    public function __construct(public string $id)
    {
        $this->label = $id;
        $this->validate();
    }

    public static function make(string $id): static
    {
        return new static($id);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function value(string|int $value): static
    {
        $this->value = (string) $value;

        return $this;
    }

    public function url(string $url): static
    {
        $this->url = $url;
        $this->validate();

        return $this;
    }

    public function callbackUrl(string $url): static
    {
        $this->callbackUrl = $url;
        $this->validate();

        return $this;
    }

    public function primary(): static
    {
        $this->style = 'primary';

        return $this;
    }

    public function danger(): static
    {
        $this->style = 'danger';

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->label;
    }

    public function validate(): void
    {
        if ($this->id === '' || str_contains($this->id, '|')) {
            throw new InvalidArgumentException('A portable card action ID must not be empty and may not contain [|].');
        }

        if ($this->label === '') {
            throw new InvalidArgumentException('A portable card action label must not be empty.');
        }

        if ($this->url !== null && ! str_starts_with($this->url, 'https://') && ! str_starts_with($this->url, 'http://')) {
            throw new InvalidArgumentException("A portable card action URL must start with [http://] or [https://], got [{$this->url}].");
        }

        if ($this->callbackUrl !== null && ! str_starts_with($this->callbackUrl, 'https://') && ! str_starts_with($this->callbackUrl, 'http://')) {
            throw new InvalidArgumentException('A portable card callback URL must be an absolute HTTP URL.');
        }

        if ($this->url !== null && $this->callbackUrl !== null) {
            throw new InvalidArgumentException('A portable card button cannot open a URL and deliver an action callback.');
        }

        if (! in_array($this->style, ['default', 'primary', 'danger'], true)) {
            throw new InvalidArgumentException("Unsupported portable card action style [{$this->style}].");
        }
    }
}
