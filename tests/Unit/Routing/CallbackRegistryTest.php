<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Routing\CallbackRegistry;

it('stores callback destinations outside platform action payloads', function (): void {
    $card = Card::make('Approval')->children(Actions::make(
        Button::make('approve')->value('order-123')->callbackUrl('https://hooks.example.com/approval'),
    ));
    $button = BlockKitRenderer::render($card)['blocks'][1]['elements'][0];

    expect($button['value'])->toStartWith(CallbackRegistry::PREFIX)
        ->and($button['value'])->not->toContain('hooks.example.com', 'order-123');

    $callback = app(CallbackRegistry::class)->resolve($button['value']);

    expect($callback?->url)->toBe('https://hooks.example.com/approval')
        ->and($callback?->value)->toBe('order-123');
});

it('keeps the original value when the same card is rendered twice', function (): void {
    $card = Card::make('Approval')->children(Actions::make(
        Button::make('approve')->value('order-123')->callbackUrl('https://hooks.example.com/approval'),
    ));

    $first = BlockKitRenderer::render($card)['blocks'][1]['elements'][0]['value'];
    $second = BlockKitRenderer::render($card)['blocks'][1]['elements'][0]['value'];

    expect($second)->toBe($first);

    $callback = app(CallbackRegistry::class)->resolve($second);

    expect($callback?->url)->toBe('https://hooks.example.com/approval')
        ->and($callback?->value)->toBe('order-123');
});
