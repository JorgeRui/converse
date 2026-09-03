<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Exceptions\InvalidCardException;

it('describes an action group in fallback text', function (): void {
    expect(Actions::make(Button::make('approve')->withLabel('Approve'))->fallbackText())
        ->toBe('Choose an action');
});

it('rejects an action group without controls', function (): void {
    Actions::make();
})->throws(InvalidCardException::class, 'between 1 and 25 controls');

it('rejects an action group beyond the control limit', function (): void {
    Actions::make(...array_map(fn (int $index): Button => Button::make("action-{$index}")->withLabel('Go'), range(1, 26)));
})->throws(InvalidCardException::class, 'between 1 and 25 controls');

it('hands out a fresh child collection that callers cannot write back into', function (): void {
    $actions = Actions::make(Button::make('approve')->withLabel('Approve'));

    $actions->children()->pop();

    expect($actions->children())->toHaveCount(1);
});
