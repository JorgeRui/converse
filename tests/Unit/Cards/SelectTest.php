<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Select;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects an empty select ID', function (): void {
    Select::make('')->option('High', 'high')->validate();
})->throws(InvalidCardException::class, 'select ID must not be empty');

it('rejects a select without options', function (): void {
    Select::make('priority')->validate();
})->throws(InvalidCardException::class, 'between 1 and 100 options');

it('reads back the presentation the select was given', function (): void {
    $select = Select::make('priority')
        ->withLabel('Priority')
        ->withPlaceholder('Pick one')
        ->option('High', 'high', 'Ship today');

    expect($select->id())->toBe('priority')
        ->and($select->label())->toBe('Priority')
        ->and($select->placeholder())->toBe('Pick one')
        ->and($select->options())->toHaveCount(1)
        ->and($select->options()[0]->description())->toBe('Ship today');
});

it('falls back to the select label, then a generic prompt', function (): void {
    expect(Select::make('priority')->withLabel('Priority')->fallbackText())->toBe('Priority')
        ->and(Select::make('priority')->fallbackText())->toBe('Choose an option');
});

it('derives a new select instead of rewriting the one it was given', function (): void {
    $select = Select::make('plan');

    $derived = $select->withLabel('Plan')->withPlaceholder('Choose a plan')->option('Pro', 'pro');

    expect($select->label())->toBeNull()
        ->and($select->placeholder())->toBeNull()
        ->and($select->options())->toBeEmpty()
        ->and($derived)->not->toBe($select)
        ->and($derived->label())->toBe('Plan')
        ->and($derived->placeholder())->toBe('Choose a plan')
        ->and($derived->options())->toHaveCount(1);
});

it('hands out a fresh option collection that callers cannot write back into', function (): void {
    $select = Select::make('priority')->option('High', 'high');

    $select->options()->pop();

    expect($select->options())->toHaveCount(1);
});
