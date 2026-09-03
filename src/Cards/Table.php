<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class Table implements CardElement
{
    /** @var array<int, string> */
    protected array $headers = [];

    /** @var array<int, array<int, string>> */
    protected array $rows = [];

    protected ?string $caption = null;

    protected ?int $pageSize = null;

    public static function make(): static
    {
        return new static;
    }

    /** @return array<int, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** @return array<int, array<int, string>> */
    public function rows(): array
    {
        return $this->rows;
    }

    public function caption(): ?string
    {
        return $this->caption;
    }

    public function pageSize(): ?int
    {
        return $this->pageSize;
    }

    /** @param  array<int, string>  $headers */
    public function withHeaders(array $headers): static
    {
        $table = clone $this;
        $table->headers = array_values($headers);

        return $table;
    }

    /** @param  array<int, string>  $row */
    public function row(array $row): static
    {
        $table = clone $this;
        $table->rows = [...$this->rows, array_values($row)];

        return $table;
    }

    public function withCaption(string $caption): static
    {
        $table = clone $this;
        $table->caption = $caption;

        return $table;
    }

    public function withPageSize(int $pageSize): static
    {
        $table = clone $this;
        $table->pageSize = $pageSize;

        return $table;
    }

    public function fallbackText(): string
    {
        return collect([$this->headers, ...$this->rows])
            ->map(fn (array $row): string => implode(' | ', $row))
            ->implode("\n");
    }

    public function validate(): void
    {
        $columns = count($this->headers);

        if ($columns === 0 || $columns > 20 || count($this->rows) > 100 || in_array('', $this->headers, true)) {
            throw new InvalidCardException('Portable tables require between 1 and 20 non-empty headers and at most 100 rows.');
        }

        if (array_any($this->rows, fn (array $row): bool => count($row) !== $columns)) {
            throw new InvalidCardException('Every portable table row must match the header column count.');
        }

        if ($this->caption === '' || ($this->pageSize !== null && $this->pageSize < 1)) {
            throw new InvalidCardException('Portable table captions must not be empty and page size must be positive.');
        }
    }
}
