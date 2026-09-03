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
        $card = clone $this;
        $card->subtitle = $subtitle;

        return $card;
    }

    public function withChildren(CardElement ...$children): static
    {
        $card = clone $this;
        $card->children = array_values($children);

        return $card;
    }

    public function add(CardElement $child): static
    {
        return $this->withChildren(...[...$this->children, $child]);
    }

    public function withFallback(string $fallback): static
    {
        $card = clone $this;
        $card->fallback = $fallback;

        return $card;
    }

    /** @param  array<string, mixed>  $payload */
    public function withRaw(string $driver, array $payload): static
    {
        $card = clone $this;
        $card->raw = [...$this->raw, $driver => $payload];

        return $card;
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
