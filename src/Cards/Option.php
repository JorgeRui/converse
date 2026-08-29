<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

class Option
{
    public function __construct(public string $label, public string $value, public ?string $description = null)
    {
        $this->validate();
    }

    public function validate(): void
    {
        if ($this->label === '' || $this->value === '' || $this->description === '') {
            throw new InvalidCardException('Portable select option labels and values must not be empty.');
        }
    }
}
