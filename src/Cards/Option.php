<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

class Option
{
    public function __construct(public string $label, public string $value, public ?string $description = null)
    {
        $this->validate();
    }

    public function validate(): void
    {
        if ($this->label === '' || $this->value === '' || $this->description === '') {
            throw new InvalidArgumentException('Portable select option labels and values must not be empty.');
        }
    }
}
