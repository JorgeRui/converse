<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Telegram\KeyboardRenderer;

it('falls selects back to normalized callbacks', function (): void {
    $card = Card::make('Priority')->children(Actions::make(
        Select::make('priority')->option('High', 'high')->option('Low', 'low'),
    ));
    $keyboard = KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'];

    expect($keyboard)->toBe([
        [['text' => 'High', 'callback_data' => 'priority|high']],
        [['text' => 'Low', 'callback_data' => 'priority|low']],
    ]);
});

it('renders tables as HTML in rich messages', function (): void {
    $card = Card::make('Payments')->children(Table::make()
        ->headers(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->caption('Invoices')
        ->pageSize(10));

    expect(KeyboardRenderer::renderRich($card)['rich_message']['html'])
        ->toContain('<table bordered>', '<th>Name</th>', '<td>Alice</td>');
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->children(Section::make(
        Text::make('Invoice is ready.'),
        CardLink::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice')->url('https://example.com/invoices/123')),
    ));

    expect(KeyboardRenderer::render($card)['text'])
        ->toContain('<a href="https://example.com/invoices/123">View invoice</a>');
});

it('renders image elements in rich cards', function (): void {
    $card = Card::make()->children(Image::make('https://example.com/photo.jpg', 'A photo'));

    expect(KeyboardRenderer::renderRich($card)['rich_message']['html'])
        ->toBe('<figure><img src="https://example.com/photo.jpg"/><figcaption>A photo</figcaption></figure>');
});

it('lets raw payloads bypass the renderer', function (): void {
    expect(KeyboardRenderer::render(Card::make('Portable')->raw('telegram', ['text' => 'Native'])))
        ->toBe(['text' => 'Native']);
});

it('renders subtitles, dividers, fields, and tables as plain text', function (): void {
    $card = Card::make('Invoice')
        ->subtitle('Awaiting review')
        ->children(
            Divider::make(),
            Fields::make(Field::make('Customer', 'Jane')),
            Table::make()->headers(['Name'])->row(['Alice']),
        );

    expect(KeyboardRenderer::render($card)['text'])
        ->toContain('<i>Awaiting review</i>', '———', "<b>Customer</b>\nJane", '<pre>');
});

it('falls back to the card fallback text when only actions render', function (): void {
    $card = Card::make()->fallback('Nothing to show')->children(Actions::make(Button::make('go')->label('Go')));

    expect(KeyboardRenderer::render($card)['text'])->toBe('Nothing to show');
});

it('rejects card text beyond the Telegram length limit', function (): void {
    KeyboardRenderer::render(Card::make()->children(Text::make(str_repeat('a', 4097))));
})->throws(RuntimeException::class, 'between 1 and 4096 characters');

it('rejects callback data beyond the Telegram byte limit', function (): void {
    KeyboardRenderer::render(Card::make('Priority')->children(Actions::make(
        Select::make(str_repeat('p', 60))->option('High', 'high'),
    )));
})->throws(RuntimeException::class, 'exceeds the 64 byte callback data limit');
