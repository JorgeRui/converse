<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Actions implements CardElement
{
    /** @var array<int, ActionElement> */
    protected array $children;

    public function __construct(ActionElement ...$children)
    {
        $this->children = array_values($children);
        $this->validate();
    }

    public static function make(ActionElement ...$children): static
    {
        return new static(...$children);
    }

    /** @return array<int, ActionElement> */
    public function children(): array
    {
        return $this->children;
    }

    public function withChildren(ActionElement ...$children): static
    {
        $actions = clone $this;
        $actions->children = array_values($children);
        $actions->validate();

        return $actions;
    }

    public function fallbackText(): string
    {
        return 'Choose an action';
    }

    public function validate(): void
    {
        if ($this->children === [] || count($this->children) > 25) {
            throw new InvalidCardException('Portable card action groups require between 1 and 25 controls.');
        }

        collect($this->children)->each->validate();
    }
}
