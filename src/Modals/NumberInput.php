<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class NumberInput implements Input
{
    public ?string $placeholder = null;

    public int|float|null $initialValue = null;

    public int|float|null $min = null;

    public int|float|null $max = null;

    public bool $decimal = false;

    public bool $optional = false;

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

    public function initialValue(int|float $value): static
    {
        $this->initialValue = $value;

        return $this;
    }

    public function min(int|float $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function decimal(bool $decimal = true): static
    {
        $this->decimal = $decimal;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }
}
