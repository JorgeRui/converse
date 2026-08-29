<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

function approvalCard(): Card
{
    return Card::make('Approval')->children(Actions::make(
        Button::make('approve')->value('order-123')->callbackUrl('https://hooks.example.com/approval'),
    ));
}

function renderApproval(?Card $card = null, ?ThreadId $threadId = null): string
{
    $payload = app(ThreadContext::class)->for(
        $threadId ?? threadId(),
        fn (): array => BlockKitRenderer::render($card ?? approvalCard()),
    );

    return (string) $payload['blocks'][1]['elements'][0]['value'];
}

function click(string $token, string $actionId = 'approve', ?ThreadId $threadId = null): Action
{
    return new Action($threadId ?? threadId(), $actionId, new User('U1'), value: $token);
}

it('stores callback destinations outside platform action payloads', function (): void {
    $token = renderApproval();

    expect($token)->toStartWith(CallbackRegistry::PREFIX)
        ->and($token)->not->toContain('hooks.example.com', 'order-123');

    $callback = app(CallbackRegistry::class)->resolve(click($token));

    expect($callback?->url)->toBe('https://hooks.example.com/approval')
        ->and($callback?->value)->toBe('order-123');
});

it('keeps the original value when the same card is rendered twice', function (): void {
    $card = approvalCard();

    $first = renderApproval($card);
    $second = renderApproval($card);

    expect($second)->toBe($first);

    $callback = app(CallbackRegistry::class)->resolve(click($second));

    expect($callback?->url)->toBe('https://hooks.example.com/approval')
        ->and($callback?->value)->toBe('order-123');
});

it('does not resolve a token replayed from another channel', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, threadId: threadId(channel: 'C2'))))->toBeNull();
});

it('does not resolve a token replayed from another connection', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, threadId: threadId('telegram'))))->toBeNull();
});

it('does not resolve a token replayed under another action', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, 'deny')))->toBeNull();
});

it('resolves a token from any thread within the bound channel', function (): void {
    $token = renderApproval();

    $callback = app(CallbackRegistry::class)->resolve(click($token, threadId: threadId(thread: '1700000000.000100')));

    expect($callback?->value)->toBe('order-123');
});

it('issues a fresh token when the same card is rendered into another channel', function (): void {
    $card = approvalCard();

    $first = renderApproval($card);
    $second = renderApproval($card, threadId(channel: 'C2'));

    expect($second)->not->toBe($first);

    $registry = app(CallbackRegistry::class);

    expect($registry->resolve(click($second, threadId: threadId(channel: 'C2')))?->value)->toBe('order-123')
        ->and($registry->resolve(click($first))?->value)->toBe('order-123');
});

it('refuses to render a callback button outside of a thread', function (): void {
    BlockKitRenderer::render(approvalCard());
})->throws(InvalidActionCallbackException::class);
