<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Text;

it('prefers an explicit fallback over the title', function (): void {
    expect(Card::make('Order #1234')->fallback('Order needs review')->fallbackText())
        ->toBe('Order needs review');
});

it('falls back to the title when no fallback is set', function (): void {
    expect(Card::make('Order #1234')->fallbackText())->toBe('Order #1234');
});

it('derives a fallback from the first child that has text', function (): void {
    $card = Card::make()->children(
        Divider::make(),
        Text::make('Please review this order.'),
        Actions::make(Button::make('approve')->label('Approve')),
    );

    expect($card->fallbackText())->toBe('Please review this order.');
});

it('has no fallback text for a titleless card without textual children', function (): void {
    expect(Card::make()->children(Divider::make())->fallbackText())->toBeEmpty();
});
