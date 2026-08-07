<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Discord\ComponentRenderer;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Drivers\Telegram\KeyboardRenderer;

function refundCard(): Card
{
    return Card::make('Refund request')
        ->text('**Order #1042** — $49.00')
        ->fields(['Customer' => 'Jane', 'Plan' => 'Pro'])
        ->actions(
            Button::make('approve-refund')->label('Approve')->value('1042')->primary(),
            Button::make('deny-refund')->label('Deny')->danger(),
        )
        ->fallback('Refund request for order #1042');
}

it('renders a card as Slack Block Kit', function () {
    $payload = (new BlockKitRenderer)->render(refundCard());

    expect($payload['text'])->toBe('Refund request for order #1042')
        ->and($payload['blocks'][0])->toBe(['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => 'Refund request']])
        ->and($payload['blocks'][1]['text']['text'])->toBe('**Order #1042** — $49.00')
        ->and($payload['blocks'][2]['fields'][0]['text'])->toBe("*Customer*\nJane")
        ->and($payload['blocks'][3]['elements'][0])->toBe([
            'type' => 'button',
            'action_id' => 'approve-refund',
            'text' => ['type' => 'plain_text', 'text' => 'Approve'],
            'value' => '1042',
            'style' => 'primary',
        ])
        ->and($payload['blocks'][3]['elements'][1]['style'])->toBe('danger')
        ->and($payload['blocks'][3]['elements'][1])->not->toHaveKey('value');
});

it('renders a card as a Telegram inline keyboard', function () {
    $payload = (new KeyboardRenderer)->render(refundCard());

    expect($payload['text'])->toBe("*Refund request*\n**Order #1042** — $49.00\nCustomer: Jane\nPlan: Pro")
        ->and($payload['reply_markup']['inline_keyboard'][0][0])->toBe(['text' => 'Approve', 'callback_data' => 'approve-refund|1042'])
        ->and($payload['reply_markup']['inline_keyboard'][0][1])->toBe(['text' => 'Deny', 'callback_data' => 'deny-refund']);
});

it('renders a card as Discord embeds and components', function () {
    $payload = (new ComponentRenderer)->render(refundCard());

    expect($payload['embeds'][0]['title'])->toBe('Refund request')
        ->and($payload['embeds'][0]['description'])->toBe('**Order #1042** — $49.00')
        ->and($payload['embeds'][0]['fields'][0])->toBe(['name' => 'Customer', 'value' => 'Jane', 'inline' => true])
        ->and($payload['components'][0]['components'][0])->toBe([
            'type' => 2,
            'style' => 1,
            'label' => 'Approve',
            'custom_id' => 'approve-refund|1042',
        ])
        ->and($payload['components'][0]['components'][1]['style'])->toBe(4);
});

it('lets a raw payload bypass the renderer per driver', function () {
    $card = Card::make('Portable')->raw('slack', ['blocks' => [['type' => 'divider']]]);

    expect((new BlockKitRenderer)->render($card))->toBe(['blocks' => [['type' => 'divider']]])
        ->and((new KeyboardRenderer)->render($card)['text'])->toBe('*Portable*');
});
