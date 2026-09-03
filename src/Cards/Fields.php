<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Fields implements CardElement
{
    /** @var array<int, Field> */
    protected array $children;

    public function __construct(Field ...$fields)
    {
        $this->children = array_values($fields);
        $this->validate();
    }

    public static function make(Field ...$fields): static
    {
        return new static(...$fields);
    }

    /** @return array<int, Field> */
    public function children(): array
    {
        return $this->children;
    }

    public function fallbackText(): string
    {
        return collect($this->children)->map->fallbackText()->implode("\n");
    }

    public function validate(): void
    {
        if ($this->children === [] || count($this->children) > 25) {
            throw new InvalidCardException('Portable card field groups require between 1 and 25 fields.');
        }

        collect($this->children)->each->validate();
    }
}
