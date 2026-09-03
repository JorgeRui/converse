<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

/** @phpstan-consistent-constructor */
class Section implements CardElement
{
    /** @var array<int, CardElement> */
    protected array $children;

    public function __construct(CardElement ...$children)
    {
        $this->children = array_values($children);
    }

    public static function make(CardElement ...$children): static
    {
        return new static(...$children);
    }

    /** @return array<int, CardElement> */
    public function children(): array
    {
        return $this->children;
    }

    public function withChildren(CardElement ...$children): static
    {
        $section = clone $this;
        $section->children = array_values($children);

        return $section;
    }

    public function add(CardElement $child): static
    {
        return $this->withChildren(...[...$this->children, $child]);
    }

    public function fallbackText(): string
    {
        return collect($this->children)->map->fallbackText()->filter()->implode("\n");
    }

    public function validate(): void
    {
        collect($this->children)->each->validate();
    }
}
