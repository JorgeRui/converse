<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class OptionGroup
{
    /** @var array<int, SelectOption> */
    public array $options = [];

    public function __construct(public string $label) {}

    public static function make(string $label): static
    {
        return new static($label);
    }

    public function options(SelectOption ...$options): static
    {
        $this->options = array_values($options);

        return $this;
    }
}
