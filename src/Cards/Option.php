<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\InvalidCardException;

class Option
{
    public function __construct(protected string $label, protected string $value, protected ?string $description = null)
    {
        $this->validate();
    }

    public function label(): string
    {
        return $this->label;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function validate(): void
    {
        if ($this->label === '' || $this->value === '' || $this->description === '') {
            throw new InvalidCardException('Portable select option labels and values must not be empty.');
        }

        if (Str::length($this->label) > 75 || Str::length($this->value) > 75 || Str::length((string) $this->description) > 75) {
            throw new InvalidCardException('Portable select option text must not exceed 75 characters.');
        }
    }
}
