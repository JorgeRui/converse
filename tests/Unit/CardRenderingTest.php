<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Drivers\Telegram\KeyboardRenderer;
use Laravel\Converse\Drivers\WhatsApp\CardRenderer;

function refundCard(): Card
{
    return Card::make('Refund request')
        ->subtitle('Review required')
        ->image('https://example.com/refund.png', 'Refund receipt')
        ->text('**Order #1042** — $49.00')
        ->fields(['Customer' => 'Jane', 'Plan' => 'Pro'])
        ->actions(
            Button::make('approve-refund')->label('Approve')->value('1042')->primary(),
            Button::make('deny-refund')->label('Deny')->danger(),
        )
        ->fallback('Refund request for order #1042');
}

it('renders a card as Slack Block Kit', function (): void {
    $payload = BlockKitRenderer::render(refundCard());

    expect($payload['text'])->toBe('Refund request for order #1042')
        ->and($payload['blocks'])->toHaveCount(1)
        ->and($payload['blocks'][0]['type'])->toBe('container')
        ->and($payload['blocks'][0]['title'])->toBe(['type' => 'plain_text', 'text' => 'Refund request', 'emoji' => true])
        ->and($payload['blocks'][0]['subtitle'])->toBe(['type' => 'mrkdwn', 'text' => 'Review required'])
        ->and($payload['blocks'][0]['child_blocks'][0])->toMatchArray(['type' => 'image', 'image_url' => 'https://example.com/refund.png', 'alt_text' => 'Refund receipt'])
        ->and($payload['blocks'][0]['child_blocks'][1]['text']['text'])->toBe('*Order #1042* — $49.00')
        ->and($payload['blocks'][0]['child_blocks'][2]['fields'][0]['text'])->toBe("*Customer*\nJane")
        ->and($payload['blocks'][0]['child_blocks'][3]['elements'][0])->toBe([
            'type' => 'button',
            'action_id' => 'approve-refund',
            'text' => ['type' => 'plain_text', 'text' => 'Approve', 'emoji' => true],
            'value' => '1042',
            'style' => 'primary',
        ])
        ->and($payload['blocks'][0]['child_blocks'][3]['elements'][1]['style'])->toBe('danger')
        ->and($payload['blocks'][0]['child_blocks'][3]['elements'][1])->not->toHaveKey('value');
});

it('renders a card as a Telegram inline keyboard', function (): void {
    $payload = KeyboardRenderer::render(refundCard());
    $rich = KeyboardRenderer::renderRich(refundCard());

    expect($payload['parse_mode'])->toBe('HTML')
        ->and($payload['text'])->toBe("<b>Refund request</b>\n<i>Review required</i>\n\n<b>Order #1042</b> — $49.00\n\n<b>Customer</b>\nJane\n\n<b>Plan</b>\nPro")
        ->and($payload['reply_markup']['inline_keyboard'][0][0])->toBe(['text' => 'Approve', 'callback_data' => 'approve-refund|1042'])
        ->and($payload['reply_markup']['inline_keyboard'][0][1])->toBe(['text' => 'Deny', 'callback_data' => 'deny-refund'])
        ->and($rich['rich_message']['html'])->toBe('<h1>Refund request</h1><footer>Review required</footer><figure><img src="https://example.com/refund.png"/><figcaption>Refund receipt</figcaption></figure><p><b>Order #1042</b> — $49.00</p><table bordered><tr><th>Customer</th><td>Jane</td></tr><tr><th>Plan</th><td>Pro</td></tr></table>')
        ->and($rich['reply_markup'])->toBe($payload['reply_markup']);
});

it('renders image-only Telegram rich cards without weakening classic text validation', function (): void {
    $card = Card::make()->image('https://example.com/photo.jpg', 'A photo');

    expect(KeyboardRenderer::renderRich($card)['rich_message']['html'])
        ->toBe('<figure><img src="https://example.com/photo.jpg"/><figcaption>A photo</figcaption></figure>')
        ->and(fn (): array => KeyboardRenderer::render($card))
        ->toThrow(RuntimeException::class, 'between 1 and 4096');
});

it('renders a card as WhatsApp reply buttons', function (): void {
    $payload = CardRenderer::render(refundCard());

    expect($payload['type'])->toBe('interactive')
        ->and($payload['interactive']['header']['text'])->toBe('Refund request')
        ->and($payload['interactive']['body']['text'])->toContain('Review required', '*Customer:* Jane')
        ->and($payload['interactive']['action']['buttons'][0]['reply'])->toBe([
            'id' => 'approve-refund|1042',
            'title' => 'Approve',
        ]);
});

it('lets a raw payload bypass the renderer per driver', function (): void {
    $card = Card::make('Portable')->raw('slack', ['blocks' => [['type' => 'divider']]]);
    $telegram = Card::make('Portable')->raw('telegram', ['rich_message' => ['html' => '<p>Native</p>']]);

    expect(BlockKitRenderer::render($card))->toBe(['blocks' => [['type' => 'divider']], 'text' => 'Portable'])
        ->and(KeyboardRenderer::render($card)['text'])->toBe('<b>Portable</b>')
        ->and(KeyboardRenderer::renderRich($telegram))->toBe(['rich_message' => ['html' => '<p>Native</p>']])
        ->and(CardRenderer::render(Card::make('Portable')->raw('whatsapp', ['type' => 'location'])))->toBe(['type' => 'location']);
});

it('chunks fields and actions to each platform layout', function (): void {
    $fields = [];

    foreach (range(1, 11) as $index) {
        $fields["Field {$index}"] = "Value {$index}";
    }

    $buttons = array_map(
        fn (int $index): Button => Button::make("action-{$index}")->label("Action {$index}"),
        range(1, 6),
    );
    $card = Card::make('Layout')->fields($fields)->actions(...$buttons);

    expect(BlockKitRenderer::render($card)['blocks'][0]['child_blocks'])->toHaveCount(3)
        ->and(CardRenderer::render($card)['type'])->toBe('text')
        ->and(KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'])->toHaveCount(3);
});

it('preserves legal zero values across renderers', function (): void {
    $card = Card::make('0')->text('0')->actions(Button::make('zero')->value(0));

    expect(BlockKitRenderer::render($card)['blocks'][0]['child_blocks'][1]['elements'][0]['value'])->toBe('0')
        ->and(CardRenderer::render($card)['interactive']['action']['buttons'][0]['reply']['id'])->toBe('zero|0')
        ->and(KeyboardRenderer::render($card)['text'])->toContain('<b>0</b>', "\n0");
});

it('rejects action identifiers that cannot round trip portably', function (): void {
    Button::make('ticket|close');
})->throws(InvalidArgumentException::class, 'may not contain');

it('rejects platform action payloads that exceed native limits', function (): void {
    $card = Card::make('Too long')->actions(Button::make(str_repeat('a', 65)));

    KeyboardRenderer::render($card);
})->throws(RuntimeException::class, '64 bytes');

it('applies card and keyboard validation to Telegram rich cards', function (Card $card, string $exception, string $message): void {
    expect(fn (): array => KeyboardRenderer::renderRich($card))->toThrow($exception, $message);
})->with([
    'card validation' => [tap(Card::make('Valid'), fn (Card $card) => $card->title = ''), InvalidArgumentException::class, 'must not be empty'],
    'keyboard validation' => [Card::make('Too long')->actions(Button::make(str_repeat('a', 65))), RuntimeException::class, '64 bytes'],
]);

it('enforces portable field and action counts', function (): void {
    $fields = [];

    foreach (range(1, 26) as $index) {
        $fields["Field {$index}"] = "Value {$index}";
    }

    Card::make('Too many')->fields($fields);
})->throws(InvalidArgumentException::class, 'at most 25 fields');

it('revalidates mutable card state at render time', function (): void {
    $button = Button::make('valid');
    $button->id = 'invalid|action';
    $card = Card::make('Mutable');
    $card->actions = [$button];

    CardRenderer::render($card);
})->throws(InvalidArgumentException::class, 'may not contain');

it('validates native platform content limits', function (): void {
    BlockKitRenderer::render(Card::make(str_repeat('a', 151)));
})->throws(RuntimeException::class, 'Block Kit limit');

it('validates Slack accessibility fallback limits', function (): void {
    BlockKitRenderer::render(Card::make('Fallback')->fallback(str_repeat('a', 4001)));
})->throws(RuntimeException::class, 'Block Kit limit');

it('rejects Telegram cards without visible text', function (): void {
    KeyboardRenderer::render(Card::make()->text('``'));
})->throws(RuntimeException::class, 'between 1 and 4096');

it('preserves inline code and word underscores while converting card formatting', function (): void {
    $card = Card::make('Formatting')->text('Use `**literal**` with order_id, _emphasis_, ~~old~~, and **bold `code`**.');

    expect(BlockKitRenderer::render($card)['blocks'][0]['child_blocks'][0]['text']['text'])
        ->toBe('Use `**literal**` with order_id, _emphasis_, ~old~, and *bold `code`*.')
        ->and(KeyboardRenderer::render($card)['text'])
        ->toContain('<code>**literal**</code>', 'order_id', '<i>emphasis</i>', '<s>old</s>', '<b>bold </b><code>code</code>')
        ->not->toContain('<b>bold <code>');
});

it('rejects invalid mutable button presentation', function (): void {
    $button = Button::make('action');
    $button->style = 'success';

    BlockKitRenderer::render(Card::make('Invalid')->actions($button));
})->throws(InvalidArgumentException::class, 'Unsupported');

it('rejects duplicate WhatsApp action identifiers', function (): void {
    CardRenderer::render(Card::make('Duplicate')->actions(
        Button::make('same'),
        Button::make('same'),
    ));
})->throws(RuntimeException::class, 'must be unique');

it('falls back from WhatsApp buttons without losing oversized content', function (Card $card, string $expected): void {
    $payload = CardRenderer::render($card);

    expect($payload['type'])->toBe('text')
        ->and($payload['text']['body'])->toContain($expected);
})->with([
    'header limit' => [Card::make(str_repeat('t', 61))->actions(Button::make('confirm')), str_repeat('t', 61)],
    'body limit' => [Card::make('Title')->text(str_repeat('a', 1025))->actions(Button::make('confirm')), str_repeat('a', 1025)],
]);

it('falls back from duplicate WhatsApp button labels', function (): void {
    $payload = CardRenderer::render(Card::make('Choose')->actions(
        Button::make('first')->label('Same'),
        Button::make('second')->label('Same'),
    ));

    expect($payload['type'])->toBe('text');
});

it('converts Markdown in WhatsApp cards', function (): void {
    $payload = CardRenderer::render(Card::make('Status')->text('**Ready** and ~~waiting~~')->actions(Button::make('confirm')));

    expect($payload['interactive']['body']['text'])->toBe('*Ready* and ~waiting~');
});

it('renders link buttons and dividers across renderers', function (): void {
    $card = Card::make('Deployment')
        ->text('Build 42 finished.')
        ->divider()
        ->actions(
            Button::make('rollback')->label('Roll back')->danger(),
            Button::make('open-build')->label('View logs')->url('https://example.com/builds/42'),
        );

    $slack = BlockKitRenderer::render($card);
    $telegram = KeyboardRenderer::render($card);
    $whatsapp = CardRenderer::render($card);

    expect($slack['blocks'][0]['child_blocks'][1])->toBe(['type' => 'divider'])
        ->and($slack['blocks'][0]['child_blocks'][2]['elements'][1])->toBe([
            'type' => 'button',
            'action_id' => 'open-build',
            'text' => ['type' => 'plain_text', 'text' => 'View logs', 'emoji' => true],
            'url' => 'https://example.com/builds/42',
        ])
        ->and($telegram['reply_markup']['inline_keyboard'][0][1])->toBe(['text' => 'View logs', 'url' => 'https://example.com/builds/42'])
        ->and($whatsapp['interactive']['body']['text'])->toContain('View logs: https://example.com/builds/42');
});

it('keeps title-only cards and long subtitles on classic Slack blocks', function (): void {
    $title = BlockKitRenderer::render(Card::make('Complete'));
    $subtitle = BlockKitRenderer::render(Card::make('Notice')->subtitle(str_repeat('a', 151))->text('Details'));

    expect($title['blocks'])->toBe([
        ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => 'Complete', 'emoji' => true]],
    ])->and($subtitle['blocks'][0]['type'])->toBe('header')
        ->and($subtitle['blocks'][1]['type'])->toBe('context')
        ->and($subtitle['blocks'][2]['type'])->toBe('section');
});

it('rejects action URLs that are not absolute HTTP links', function (): void {
    Button::make('open')->url('/builds/42');
})->throws(InvalidArgumentException::class, 'must start with');
