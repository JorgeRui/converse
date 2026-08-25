<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\WhatsApp\CardRenderer;

it('renders one select as a native list', function (): void {
    $card = Card::make('Set priority')->children(
        Text::make('Choose the order priority.'),
        Actions::make(Select::make('priority')->label('Priority')->option('High', 'high', 'Urgent')->option('Low', 'low')),
    );
    $payload = CardRenderer::render($card);

    expect($payload['interactive']['type'])->toBe('list')
        ->and($payload['interactive']['action']['button'])->toBe('Priority')
        ->and($payload['interactive']['action']['sections'][0]['rows'][0])->toBe([
            'id' => 'priority|high',
            'title' => 'High',
            'description' => 'Urgent',
        ]);
});

it('falls unsupported action layouts back without losing choices', function (): void {
    $card = Card::make('Choose')->children(Actions::make(
        Select::make('priority')->option('High', 'high')->option('Low', 'low'),
        Button::make('cancel')->label('Cancel'),
    ));
    $payload = CardRenderer::render($card);

    expect($payload['type'])->toBe('text')
        ->and($payload['text']['body'])->toContain('1. High', '2. Low', '[Cancel]');
});

it('renders tables semantically', function (): void {
    $card = Card::make('Payments')->children(Table::make()
        ->headers(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->caption('Invoices')
        ->pageSize(10));

    expect(CardRenderer::render($card)['text']['body'])
        ->toContain('Name | Status | Amount', 'Alice | Paid | $100');
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->children(Section::make(
        Text::make('Invoice is ready.'),
        CardLink::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice')->url('https://example.com/invoices/123')),
    ));

    expect(CardRenderer::render($card)['text']['body'])->toContain(
        'View invoice: https://example.com/invoices/123',
        'Open invoice: https://example.com/invoices/123',
    );
});

it('lets raw payloads bypass the renderer', function (): void {
    expect(CardRenderer::render(Card::make('Portable')->raw('whatsapp', ['type' => 'location'])))
        ->toBe(['type' => 'location']);
});
