<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

/** @phpstan-consistent-constructor */
class Section implements CardElement
{
    /** @var array<int, CardElement> */
    public array $children;

    public function __construct(CardElement ...$children)
    {
        $this->children = array_values($children);
    }

    public static function make(CardElement ...$children): static
    {
        return new static(...$children);
    }

    public function add(CardElement $child): static
    {
        $this->children[] = $child;

        return $this;
    }

    public function fallbackText(): string
    {
        return implode("\n", array_filter(array_map(fn (CardElement $child): string => $child->fallbackText(), $this->children)));
    }

    public function validate(): void
    {
        foreach ($this->children as $child) {
            $child->validate();
        }
    }
}
