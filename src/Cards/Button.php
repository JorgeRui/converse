<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

/** @phpstan-consistent-constructor */
class Button
{
    public string $label;

    public ?string $value = null;

    public string $style = 'default';

    public function __construct(public string $id)
    {
        $this->label = $id;
    }

    public static function make(string $id): static
    {
        return new static($id);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function value(string|int $value): static
    {
        $this->value = (string) $value;

        return $this;
    }

    public function primary(): static
    {
        $this->style = 'primary';

        return $this;
    }

    public function danger(): static
    {
        $this->style = 'danger';

        return $this;
    }
}
