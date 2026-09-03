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

it('derives a new card instead of rewriting the one it was given', function (): void {
    $card = Card::make('Order #1234');

    $derived = $card
        ->withSubtitle('Review required')
        ->withFallback('Order needs review')
        ->withRaw('slack', ['blocks' => []])
        ->add(Text::make('Please review this order.'));

    expect($card->subtitle())->toBeNull()
        ->and($card->fallback())->toBeNull()
        ->and($card->raw())->toBeEmpty()
        ->and($card->children())->toBeEmpty()
        ->and($derived)->not->toBe($card)
        ->and($derived->subtitle())->toBe('Review required')
        ->and($derived->fallback())->toBe('Order needs review')
        ->and($derived->raw())->toBe(['slack' => ['blocks' => []]])
        ->and($derived->children())->toHaveCount(1);
});

it('hands out a fresh child collection that callers cannot write back into', function (): void {
    $card = Card::make('Order #1234')->add(Text::make('Please review this order.'));
    $derived = $card->withSubtitle('Review required');

    $derived->children()->prepend(Divider::make());

    expect($card->children())->toHaveCount(1)
        ->and($derived->children())->toHaveCount(1);
});
