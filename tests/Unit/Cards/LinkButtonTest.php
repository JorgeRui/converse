<?php

declare(strict_types=1);

use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Exceptions\InvalidCardException;

it('falls back to the link button label beside its URL', function (): void {
    $button = LinkButton::make('Open the order', 'https://example.com/orders/1042');

    expect($button->label())->toBe('Open the order')
        ->and($button->url())->toBe('https://example.com/orders/1042')
        ->and($button->fallbackText())->toBe('Open the order: https://example.com/orders/1042');
});

it('rejects an empty link button label', function (): void {
    LinkButton::make('', 'https://example.com');
})->throws(InvalidCardException::class, 'link button label must not be empty');

it('rejects a link button URL that is not absolute HTTP', function (): void {
    LinkButton::make('Open', 'example.com');
})->throws(InvalidCardException::class, 'link button URL must be an absolute HTTP URL');
