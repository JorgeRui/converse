<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Field implements CardElement
{
    public function __construct(public string $label, public string $value)
    {
        $this->validate();
    }

    public static function make(string $label, string $value): static
    {
        return new static($label, $value);
    }

    public function fallbackText(): string
    {
        return "{$this->label}: {$this->value}";
    }

    public function validate(): void
    {
        if ($this->label === '' || $this->value === '') {
            throw new InvalidCardException('Portable card field labels and values must not be empty.');
        }
    }
}
