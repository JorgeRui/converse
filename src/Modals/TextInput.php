<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

/** @phpstan-consistent-constructor */
class TextInput implements Input
{
    public ?string $placeholder = null;

    public ?string $initialValue = null;

    public bool $optional = false;

    public bool $multiline = false;

    public ?int $maxLength = null;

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

    public function initialValue(string $value): static
    {
        $this->initialValue = $value;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }

    public function multiline(bool $multiline = true): static
    {
        $this->multiline = $multiline;

        return $this;
    }

    public function maxLength(int $length): static
    {
        $this->maxLength = $length;

        return $this;
    }
}
