<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class SelectInput implements Input
{
    public ?string $placeholder = null;

    public ?string $initialOption = null;

    public bool $optional = false;

    /** @var array<int, SelectOption|OptionGroup> */
    public array $options = [];

    public function __construct(public string $id, public string $label) {}

    public static function make(string $id, string $label): static
    {
        return new static($id, $label);
    }

    public function placeholder(string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function initialOption(string $value): static
    {
        $this->initialOption = $value;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }

    public function options(SelectOption|OptionGroup ...$options): static
    {
        $this->options = array_values($options);

        return $this;
    }
}
