<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Button implements ActionElement
{
    public string $label;

    public ?string $value = null;

    public ?string $url = null;

    public ?string $callbackUrl = null;

    public string $style = 'default';

    public bool $once = false;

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

    public function once(bool $once = true): static
    {
        $this->once = $once;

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
            throw new InvalidCardException('A portable card action ID must not be empty and may not contain [|].');
        }

        if ($this->label === '') {
            throw new InvalidCardException('A portable card action label must not be empty.');
        }

        if ($this->url !== null && ! Str::startsWith($this->url, ['http://', 'https://'])) {
            throw new InvalidCardException("A portable card action URL [{$this->url}] must start with [http://] or [https://].");
        }

        if ($this->callbackUrl !== null && ! Str::startsWith($this->callbackUrl, ['http://', 'https://'])) {
            throw new InvalidCardException('A portable card callback URL must be an absolute HTTP URL.');
        }

        if ($this->url !== null && $this->callbackUrl !== null) {
            throw new InvalidCardException('A portable card button cannot open a URL and deliver an action callback.');
        }

        if (! in_array($this->style, ['default', 'primary', 'danger'], true)) {
            throw new InvalidCardException("Unsupported portable card action style [{$this->style}].");
        }
    }
}
