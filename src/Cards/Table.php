<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use InvalidArgumentException;

/** @phpstan-consistent-constructor */
class Table implements CardElement
{
    /** @var array<int, string> */
    public array $headers = [];

    /** @var array<int, array<int, string>> */
    public array $rows = [];

    /** @var array<int, 'left'|'center'|'right'> */
    public array $align = [];

    public ?string $caption = null;

    public ?int $pageSize = null;

    public static function make(): static
    {
        return new static;
    }

    /** @param  array<int, string>  $headers */
    public function headers(array $headers): static
    {
        $this->headers = array_values($headers);

        return $this;
    }

    /** @param  array<int, string>  $row */
    public function row(array $row): static
    {
        $this->rows[] = array_values($row);

        return $this;
    }

    /** @param  array<int, 'left'|'center'|'right'>  $align */
    public function align(array $align): static
    {
        $this->align = array_values($align);

        return $this;
    }

    public function caption(string $caption): static
    {
        $this->caption = $caption;

        return $this;
    }

    public function pageSize(int $pageSize): static
    {
        $this->pageSize = $pageSize;

        return $this;
    }

    public function fallbackText(): string
    {
        $rows = [$this->headers, ...$this->rows];

        return implode("\n", array_map(fn (array $row): string => implode(' | ', $row), $rows));
    }

    public function validate(): void
    {
        $columns = count($this->headers);

        if ($columns === 0 || $columns > 20 || count($this->rows) > 100 || in_array('', $this->headers, true)) {
            throw new InvalidArgumentException('Portable tables require between 1 and 20 non-empty headers and at most 100 rows.');
        }

        foreach ($this->rows as $row) {
            if (count($row) !== $columns) {
                throw new InvalidArgumentException('Every portable table row must match the header column count.');
            }
        }

        if ($this->align !== [] && count($this->align) !== $columns) {
            throw new InvalidArgumentException('Portable table alignment must match the header column count.');
        }

        if ($this->caption === '' || ($this->pageSize !== null && $this->pageSize < 1)) {
            throw new InvalidArgumentException('Portable table captions must not be empty and page size must be positive.');
        }
    }
}
