<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Stringable;

readonly class Markdown implements Stringable
{
    public function __construct(public string $content) {}

    public static function make(string $content): self
    {
        return new self($content);
    }

    public function __toString(): string
    {
        return $this->content;
    }
}
