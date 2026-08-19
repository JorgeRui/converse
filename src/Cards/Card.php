<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Card
{
    use Macroable;

    /** @var array<int, CardElement> */
    public array $children = [];

    public ?string $subtitle = null;

    public ?string $fallback = null;

    /** @var array<string, array<string, mixed>> */
    public array $raw = [];

    public function __construct(public ?string $title = null) {}

    public static function make(?string $title = null): static
    {
        return new static($title);
    }

    public function subtitle(string $subtitle): static
    {
        $this->subtitle = $subtitle;

        return $this;
    }

    public function children(CardElement ...$children): static
    {
        $this->children = array_values($children);

        return $this;
    }

    public function add(CardElement $child): static
    {
        $this->children[] = $child;

        return $this;
    }

    public function fallback(string $fallback): static
    {
        $this->fallback = $fallback;

        return $this;
    }

    /** @param  array<string, mixed>  $payload */
    public function raw(string $driver, array $payload): static
    {
        $this->raw[$driver] = $payload;

        return $this;
    }

    public function fallbackText(): string
    {
        if ($this->fallback !== null || $this->title !== null) {
            return $this->fallback ?? $this->title;
        }

        foreach ($this->children as $child) {
            if (($fallback = $child->fallbackText()) !== '') {
                return $fallback;
            }
        }

        return '';
    }

    public function validate(): void
    {
        foreach (['title', 'subtitle', 'fallback'] as $property) {
            if ($this->{$property} === '') {
                throw new InvalidArgumentException("Card [{$property}] must not be empty.");
            }
        }

        foreach ($this->children as $child) {
            $child->validate();
        }
    }
}
