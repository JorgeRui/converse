<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Text implements CardElement
{
    public function __construct(public string $text, public bool $raw = false)
    {
        $this->validate();
    }

    public static function make(string $text): static
    {
        return new static($text);
    }

    public function raw(bool $raw = true): static
    {
        $this->raw = $raw;

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->text;
    }

    public function validate(): void
    {
        if ($this->text === '') {
            throw new InvalidCardException('Portable card text must not be empty.');
        }
    }
}
