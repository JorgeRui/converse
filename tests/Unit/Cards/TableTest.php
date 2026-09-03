<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Table;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects rows that do not match the header column count', function (): void {
    Table::make()->withHeaders(['A', 'B'])->row(['only one'])->validate();
})->throws(InvalidCardException::class, 'column count');

it('rejects a table without headers', function (): void {
    Table::make()->row(['only one'])->validate();
})->throws(InvalidCardException::class, 'between 1 and 20 non-empty headers');

it('rejects a table with an empty header', function (): void {
    Table::make()->withHeaders(['A', ''])->validate();
})->throws(InvalidCardException::class, 'between 1 and 20 non-empty headers');

it('rejects an empty caption or a non-positive page size', function (): void {
    Table::make()->withHeaders(['A'])->withCaption('Rows')->withPageSize(0)->validate();
})->throws(InvalidCardException::class, 'page size must be positive');

it('derives a new table instead of rewriting the one it was given', function (): void {
    $table = Table::make()->withHeaders(['Plan', 'Seats']);

    $derived = $table->row(['Pro', '12'])->withCaption('Active plans')->withPageSize(5);

    expect($table->rows())->toBeEmpty()
        ->and($table->caption())->toBeNull()
        ->and($table->pageSize())->toBeNull()
        ->and($derived)->not->toBe($table)
        ->and($derived->rows())->toBe([['Pro', '12']])
        ->and($derived->caption())->toBe('Active plans')
        ->and($derived->pageSize())->toBe(5);
});
