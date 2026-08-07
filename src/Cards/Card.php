<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

/** @phpstan-consistent-constructor */
class Card
{
    public ?string $text = null;

    /**
     * @var array<string, string>
     */
    public array $fields = [];

    /**
     * @var array<int, Button>
     */
    public array $actions = [];

    public ?string $fallback = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $raw = [];

    public function __construct(public ?string $title = null) {}

    public static function make(?string $title = null): static
    {
        return new static($title);
    }

    public function text(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    /**
     * @param  array<string, string>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = $fields;

        return $this;
    }

    public function actions(Button ...$buttons): static
    {
        $this->actions = array_values($buttons);

        return $this;
    }

    public function fallback(string $fallback): static
    {
        $this->fallback = $fallback;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function raw(string $driver, array $payload): static
    {
        $this->raw[$driver] = $payload;

        return $this;
    }

    public function fallbackText(): string
    {
        return $this->fallback
            ?? $this->title
            ?? $this->text
            ?? '';
    }
}
