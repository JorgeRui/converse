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
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Drivers\Telegram\KeyboardRenderer;
use Laravel\Converse\Drivers\WhatsApp\CardRenderer;

function reviewCard(): Card
{
    return Card::make('Order #1234')
        ->subtitle('Awaiting review')
        ->children(
            Text::make('Please review this order.'),
            Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120')),
            Divider::make(),
            Actions::make(Button::make('approve')->label('Approve')->primary()),
        )
        ->fallback('Order #1234 requires review');
}

it('renders ordered portable elements as Slack blocks', function (): void {
    $payload = BlockKitRenderer::render(reviewCard());

    expect(array_column($payload['blocks'], 'type'))->toBe(['header', 'context', 'section', 'section', 'divider', 'actions'])
        ->and($payload['blocks'][2]['text']['text'])->toBe('Please review this order.')
        ->and($payload['blocks'][3]['fields'][0]['text'])->toBe("*Customer*\nJane")
        ->and($payload['blocks'][5]['elements'][0]['action_id'])->toBe('approve')
        ->and($payload['text'])->toBe('Order #1234 requires review');
});

it('renders selects and radio selects natively on Slack', function (): void {
    $card = Card::make('Update')->children(Actions::make(
        Select::make('priority')->label('Priority')->placeholder('Choose priority')->option('High', 'high')->option('Low', 'low'),
        RadioSelect::make('status')->option('Open', 'open')->option('Done', 'done'),
    ));
    $actions = BlockKitRenderer::render($card)['blocks'][1]['elements'];

    expect($actions[0]['type'])->toBe('static_select')
        ->and($actions[0]['action_id'])->toBe('priority')
        ->and($actions[0]['options'][0]['value'])->toBe('high')
        ->and($actions[1]['type'])->toBe('radio_buttons');
});

it('falls selects back to normalized Telegram callbacks', function (): void {
    $card = Card::make('Priority')->children(Actions::make(
        Select::make('priority')->option('High', 'high')->option('Low', 'low'),
    ));
    $keyboard = KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'];

    expect($keyboard)->toBe([
        [['text' => 'High', 'callback_data' => 'priority|high']],
        [['text' => 'Low', 'callback_data' => 'priority|low']],
    ]);
});

it('renders one WhatsApp select as a native list', function (): void {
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

it('falls unsupported WhatsApp action layouts back without losing choices', function (): void {
    $card = Card::make('Choose')->children(Actions::make(
        Select::make('priority')->option('High', 'high')->option('Low', 'low'),
        Button::make('cancel')->label('Cancel'),
    ));
    $payload = CardRenderer::render($card);

    expect($payload['type'])->toBe('text')
        ->and($payload['text']['body'])->toContain('1. High', '2. Low', '[Cancel]');
});

it('renders tables natively where available and semantically elsewhere', function (): void {
    $card = Card::make('Payments')->children(Table::make()
        ->headers(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->caption('Invoices')
        ->pageSize(10));

    expect(BlockKitRenderer::render($card)['blocks'][1])->toMatchArray(['type' => 'data_table', 'title' => 'Invoices', 'page_size' => 10])
        ->and(KeyboardRenderer::renderRich($card)['rich_message']['html'])->toContain('<table bordered>', '<th>Name</th>', '<td>Alice</td>')
        ->and(CardRenderer::render($card)['text']['body'])->toContain('Name | Status | Amount', 'Alice | Paid | $100');
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->children(Section::make(
        Text::make('Invoice is ready.'),
        CardLink::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice')->url('https://example.com/invoices/123')),
    ));

    expect(BlockKitRenderer::render($card)['blocks'][2]['text']['text'])->toBe('<https://example.com/invoices/123|View invoice>')
        ->and(KeyboardRenderer::render($card)['text'])->toContain('<a href="https://example.com/invoices/123">View invoice</a>')
        ->and(CardRenderer::render($card)['text']['body'])->toContain('View invoice: https://example.com/invoices/123', 'Open invoice: https://example.com/invoices/123');
});

it('validates portable structure', function (): void {
    Table::make()->headers(['A', 'B'])->row(['only one'])->validate();
})->throws(InvalidArgumentException::class, 'column count');

it('lets raw payloads bypass each renderer', function (): void {
    expect(BlockKitRenderer::render(Card::make('Portable')->raw('slack', ['blocks' => []])))
        ->toBe(['blocks' => [], 'text' => 'Portable'])
        ->and(KeyboardRenderer::render(Card::make('Portable')->raw('telegram', ['text' => 'Native'])))
        ->toBe(['text' => 'Native'])
        ->and(CardRenderer::render(Card::make('Portable')->raw('whatsapp', ['type' => 'location'])))
        ->toBe(['type' => 'location']);
});

it('renders image elements in rich Telegram cards', function (): void {
    $card = Card::make()->children(Image::make('https://example.com/photo.jpg', 'A photo'));

    expect(KeyboardRenderer::renderRich($card)['rich_message']['html'])
        ->toBe('<figure><img src="https://example.com/photo.jpg"/><figcaption>A photo</figcaption></figure>');
});
