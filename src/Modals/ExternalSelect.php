<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class ExternalSelect implements Input
{
    public ?string $placeholder = null;

    public ?SelectOption $initialOption = null;

    public ?int $minQueryLength = null;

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

    public function initialOption(SelectOption $option): static
    {
        $this->initialOption = $option;

        return $this;
    }

    public function minQueryLength(int $length): static
    {
        $this->minQueryLength = $length;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }
}
