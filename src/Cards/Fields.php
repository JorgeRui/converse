<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Fields implements CardElement
{
    /** @var array<int, Field> */
    public array $children;

    public function __construct(Field ...$fields)
    {
        $this->children = array_values($fields);
        $this->validate();
    }

    public static function make(Field ...$fields): static
    {
        return new static(...$fields);
    }

    public function fallbackText(): string
    {
        return implode("\n", array_map(fn (Field $field): string => $field->fallbackText(), $this->children));
    }

    public function validate(): void
    {
        if ($this->children === [] || count($this->children) > 25) {
            throw new InvalidArgumentException('Portable card field groups require between 1 and 25 fields.');
        }

        foreach ($this->children as $field) {
            $field->validate();
        }
    }
}
