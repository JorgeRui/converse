<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Select implements ActionElement
{
    protected ?string $label = null;

    protected ?string $placeholder = null;

    /** @var array<int, Option> */
    protected array $options = [];

    public function __construct(protected string $id)
    {
        $this->validateId();
    }

    public static function make(string $id): static
    {
        return new static($id);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): ?string
    {
        return $this->label;
    }

    public function placeholder(): ?string
    {
        return $this->placeholder;
    }

    /** @return array<int, Option> */
    public function options(): array
    {
        return $this->options;
    }

    public function withLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function withPlaceholder(string $placeholder): static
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
            throw new InvalidCardException('Portable selects require between 1 and 100 options and non-empty presentation text.');
        }

        collect($this->options)->each->validate();
    }

    protected function validateId(): void
    {
        if ($this->id === '' || str_contains($this->id, '|')) {
            throw new InvalidCardException('A portable select ID must not be empty and may not contain [|].');
        }
    }
}
