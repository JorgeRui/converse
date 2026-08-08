<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class SelectOption
{
    public ?string $description = null;

    public function __construct(public string $value, public string $label) {}

    public static function make(string $value, string $label): static
    {
        return new static($value, $label);
    }

    public function description(string $description): static
    {
        $this->description = $description;

        return $this;
    }
}
