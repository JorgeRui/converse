<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Select implements ActionElement
{
    public ?string $label = null;

    public ?string $placeholder = null;

    /** @var array<int, Option> */
    public array $options = [];

    public function __construct(public string $id)
    {
        $this->validateId();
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

    public function placeholder(string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function option(string $label, string|int $value, ?string $description = null): static
    {
        $this->options[] = new Option($label, (string) $value, $description);

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->label ?? 'Choose an option';
    }

    public function validate(): void
    {
        $this->validateId();

        if ($this->label === '' || $this->placeholder === '' || $this->options === [] || count($this->options) > 100) {
            throw new InvalidArgumentException('Portable selects require between 1 and 100 options and non-empty presentation text.');
        }

        foreach ($this->options as $option) {
            $option->validate();
        }
    }

    protected function validateId(): void
    {
        if ($this->id === '' || str_contains($this->id, '|')) {
            throw new InvalidArgumentException('A portable select ID must not be empty and may not contain [|].');
        }
    }
}
