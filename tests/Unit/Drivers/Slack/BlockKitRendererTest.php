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

it('renders ordered portable elements as Slack blocks', function (): void {
    $card = Card::make('Order #1234')
        ->subtitle('Awaiting review')
        ->children(
            Text::make('Please review this order.'),
            Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120')),
            Divider::make(),
            Actions::make(Button::make('approve')->label('Approve')->primary()),
        )
        ->fallback('Order #1234 requires review');

    $payload = BlockKitRenderer::render($card);

    expect(array_column($payload['blocks'], 'type'))->toBe(['header', 'context', 'section', 'section', 'divider', 'actions'])
        ->and($payload['blocks'][2]['text']['text'])->toBe('Please review this order.')
        ->and($payload['blocks'][3]['fields'][0]['text'])->toBe("*Customer*\nJane")
        ->and($payload['blocks'][5]['elements'][0]['action_id'])->toBe('approve')
        ->and($payload['text'])->toBe('Order #1234 requires review');
});

it('renders selects and radio selects natively', function (): void {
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

it('renders tables as a native data table', function (): void {
    $card = Card::make('Payments')->children(Table::make()
        ->headers(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->caption('Invoices')
        ->pageSize(10));

    expect(BlockKitRenderer::render($card)['blocks'][1])
        ->toMatchArray(['type' => 'data_table', 'title' => 'Invoices', 'page_size' => 10]);
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->children(Section::make(
        Text::make('Invoice is ready.'),
        CardLink::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice')->url('https://example.com/invoices/123')),
    ));

    expect(BlockKitRenderer::render($card)['blocks'][2]['text']['text'])
        ->toBe('<https://example.com/invoices/123|View invoice>');
});

it('lets raw payloads bypass the renderer', function (): void {
    expect(BlockKitRenderer::render(Card::make('Portable')->raw('slack', ['blocks' => []])))
        ->toBe(['blocks' => [], 'text' => 'Portable']);
});

it('renders images and inline code', function (): void {
    $card = Card::make()->children(
        Image::make('https://example.com/photo.jpg', 'A photo'),
        Text::make('Run `composer test` first.'),
    );

    $blocks = BlockKitRenderer::render($card)['blocks'];

    expect($blocks[0])->toBe(['type' => 'image', 'image_url' => 'https://example.com/photo.jpg', 'alt_text' => 'A photo'])
        ->and($blocks[1]['text']['text'])->toBe('Run `composer test` first.');
});

it('rejects a card that exceeds a Block Kit limit', function (): void {
    BlockKitRenderer::render(Card::make(str_repeat('a', 151)));
})->throws(RuntimeException::class, 'exceeds a Block Kit limit');

it('rejects card text beyond the Slack section limit', function (): void {
    BlockKitRenderer::render(Card::make()->fallback('Long')->children(Text::make(str_repeat('a', 3001))));
})->throws(RuntimeException::class, 'exceeds the 3000 character limit');

it('rejects a card without visible content or actions', function (): void {
    BlockKitRenderer::render(Card::make());
})->throws(RuntimeException::class, 'must contain visible content or actions');
