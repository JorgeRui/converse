<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Card
{
    /** @var array<int, CardElement> */
    protected array $children = [];

    protected ?string $subtitle = null;

    protected ?string $fallback = null;

    /** @var array<string, array<string, mixed>> */
    protected array $raw = [];

    public function __construct(protected ?string $title = null) {}

    public static function make(?string $title = null): static
    {
        return new static($title);
    }

    public function title(): ?string
    {
        return $this->title;
    }

    public function subtitle(): ?string
    {
        return $this->subtitle;
    }

    /** @return array<int, CardElement> */
    public function children(): array
    {
        return $this->children;
    }

    public function fallback(): ?string
    {
        return $this->fallback;
    }

    /** @return array<string, array<string, mixed>> */
    public function raw(): array
    {
        return $this->raw;
    }

    public function withSubtitle(string $subtitle): static
    {
        $this->subtitle = $subtitle;

        return $this;
    }

    public function withChildren(CardElement ...$children): static
    {
        $this->children = array_values($children);

        return $this;
    }

    public function add(CardElement $child): static
    {
        $this->children[] = $child;

        return $this;
    }

    public function withFallback(string $fallback): static
    {
        $this->fallback = $fallback;

        return $this;
    }

    /** @param  array<string, mixed>  $payload */
    public function withRaw(string $driver, array $payload): static
    {
        $this->raw[$driver] = $payload;

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->fallback ?? $this->title ?? array_find(
            array_map(fn (CardElement $child): string => $child->fallbackText(), $this->children),
            fn (string $text): bool => $text !== '',
        ) ?? '';
    }

    public function validate(): void
    {
        foreach (['title' => $this->title, 'subtitle' => $this->subtitle, 'fallback' => $this->fallback] as $name => $value) {
            if ($value === '') {
                throw new InvalidCardException("Card [{$name}] must not be empty.");
            }
        }

        collect($this->children)->each->validate();
    }
}
