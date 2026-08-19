<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Actions implements CardElement
{
    /** @var array<int, ActionElement> */
    public array $children;

    public function __construct(ActionElement ...$children)
    {
        $this->children = array_values($children);
        $this->validate();
    }

    public static function make(ActionElement ...$children): static
    {
        return new static(...$children);
    }

    public function fallbackText(): string
    {
        return $this->children === [] ? '' : 'Choose an action';
    }

    public function validate(): void
    {
        if ($this->children === [] || count($this->children) > 25) {
            throw new InvalidArgumentException('Portable card action groups require between 1 and 25 controls.');
        }

        foreach ($this->children as $child) {
            $child->validate();
        }
    }
}
