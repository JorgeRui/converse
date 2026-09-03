<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;

it('prefers an explicit fallback over the title', function (): void {
    $card = Card::make('Order #1234')->withFallback('Order needs review');

    expect($card->fallbackText())->toBe('Order needs review')
        ->and($card->fallback())->toBe('Order needs review');
});

it('has no explicit fallback until one is set', function (): void {
    expect(Card::make('Order #1234')->fallback())->toBeNull();
});

it('falls back to the title when no fallback is set', function (): void {
    expect(Card::make('Order #1234')->fallbackText())->toBe('Order #1234');
});

it('derives a fallback from the first child that has text', function (): void {
    $card = Card::make()->withChildren(
        Divider::make(),
        Text::make('Please review this order.'),
        Actions::make(Button::make('approve')->withLabel('Approve')),
    );

    expect($card->fallbackText())->toBe('Please review this order.');
});

it('has no fallback text for a titleless card without textual children', function (): void {
    expect(Card::make()->withChildren(Divider::make())->fallbackText())->toBeEmpty();
});

it('appends children one at a time', function (): void {
    $card = Card::make()->add(Divider::make())->add(Text::make('Appended.'));

    expect($card->children())->toHaveCount(2)
        ->and($card->fallbackText())->toBe('Appended.');
});

it('rejects an empty title, subtitle, or fallback', function (): void {
    Card::make('Order')->withSubtitle('')->validate();
})->throws(InvalidCardException::class, 'Card [subtitle] must not be empty');
