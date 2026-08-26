<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Select;

it('rejects an empty select ID', function (): void {
    Select::make('')->option('High', 'high')->validate();
})->throws(InvalidArgumentException::class, 'select ID must not be empty');

it('rejects a select without options', function (): void {
    Select::make('priority')->validate();
})->throws(InvalidArgumentException::class, 'between 1 and 100 options');

it('falls back to the select label, then a generic prompt', function (): void {
    expect(Select::make('priority')->label('Priority')->fallbackText())->toBe('Priority')
        ->and(Select::make('priority')->fallbackText())->toBe('Choose an option');
});
