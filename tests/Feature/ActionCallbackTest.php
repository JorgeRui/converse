<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Callbacks\CallbackRegistry;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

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

it('signs queued action callback requests with replay and idempotency metadata', function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    config()->set('converse.callbacks.allow_private_networks', true);
    Http::fake(['hooks.example.com/*' => Http::response(status: 204)]);
    $action = new Action(
        new ThreadId('slack', 'C1', 'T1'),
        'approve',
        new Author('U123', 'Alice'),
        'order-123',
        '1700.1',
    );

    (new DeliverActionCallback('https://hooks.example.com/approval', $action, 'delivery-123'))->handle();

    Http::assertSent(function ($request): bool {
        $timestamp = $request->header('Converse-Timestamp')[0];
        $nonce = $request->header('Converse-Nonce')[0];
        $signature = $request->header('Converse-Signature')[0];
        $expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$request->body(), 'callback-secret');

        return $request->header('Converse-Delivery')[0] === 'delivery-123'
            && hash_equals($expected, $signature)
            && $request['actionId'] === 'approve'
            && $request['value'] === 'order-123'
            && $request['deliveryId'] === 'delivery-123';
    });
});

it('rejects insecure production callback destinations', function (): void {
    config()->set('converse.callbacks.allow_http', false);
    config()->set('converse.callbacks.allow_private_networks', false);
    $action = new Action(new ThreadId('slack', 'C1'), 'approve', new Author('U1'));

    (new DeliverActionCallback('http://127.0.0.1/callback', $action, 'delivery'))->handle();
})->throws(RuntimeException::class, 'HTTPS');

it('configures callback jobs for retries and a dedicated queue', function (): void {
    config()->set('converse.callbacks.tries', 4);
    config()->set('converse.callbacks.backoff', [5, 30]);
    config()->set('converse.callbacks.queue.connection', 'redis');
    config()->set('converse.callbacks.queue.queue', 'callbacks');
    $job = new DeliverActionCallback('https://example.com', new Action(new ThreadId('slack', 'C1'), 'go', new Author('U1')), 'delivery');

    expect($job->tries)->toBe(4)
        ->and($job->backoff)->toBe([5, 30])
        ->and($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('callbacks');
});

it('keeps callback jobs queueable', function (): void {
    Bus::fake();
    $action = new Action(new ThreadId('slack', 'C1'), 'go', new Author('U1'));

    DeliverActionCallback::dispatch('https://example.com', $action, 'delivery');

    Bus::assertDispatched(DeliverActionCallback::class);
});
