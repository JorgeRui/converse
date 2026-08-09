<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Card
{
    use Macroable;

    public ?string $text = null;

    public ?string $subtitle = null;

    public ?string $imageUrl = null;

    public ?string $imageAlt = null;

    /**
     * @var array<string, string>
     */
    public array $fields = [];

    /**
     * @var array<int, Button>
     */
    public array $actions = [];

    public bool $divider = false;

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

    public function subtitle(string $subtitle): static
    {
        $this->subtitle = $subtitle;

        return $this;
    }

    public function image(string $url, ?string $alt = null): static
    {
        $this->imageUrl = $url;
        $this->imageAlt = $alt;

        return $this;
    }

    /**
     * @param  array<string, string>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = $fields;
        $this->validate();

        return $this;
    }

    public function actions(Button ...$buttons): static
    {
        $this->actions = array_values($buttons);
        $this->validate();

        return $this;
    }

    public function divider(bool $divider = true): static
    {
        $this->divider = $divider;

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
        $fallback = $this->fallback
            ?? $this->title
            ?? $this->text
            ?? null;

        if ($fallback !== null) {
            return $fallback;
        }

        $label = array_key_first($this->fields);

        if ($label !== null) {
            return $label.': '.$this->fields[$label];
        }

        return $this->actions !== [] ? 'Choose an action' : '';
    }

    public function validate(): void
    {
        foreach (['title', 'subtitle', 'text', 'imageUrl', 'imageAlt', 'fallback'] as $property) {
            if ($this->{$property} === '') {
                throw new InvalidArgumentException("Card [{$property}] must not be empty.");
            }
        }

        if (count($this->fields) > 25) {
            throw new InvalidArgumentException('Portable cards support at most 25 fields.');
        }

        foreach ($this->fields as $label => $value) {
            if ($label === '' || $value === '') {
                throw new InvalidArgumentException('Portable card field labels and values must not be empty.');
            }
        }

        if (count($this->actions) > 25) {
            throw new InvalidArgumentException('Portable cards support at most 25 actions.');
        }

        foreach ($this->actions as $button) {
            $button->validate();
        }
    }
}
