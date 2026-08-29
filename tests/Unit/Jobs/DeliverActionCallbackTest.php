<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('signs queued action callback requests with replay and idempotency metadata', function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    config()->set('converse.callbacks.allow_private_networks', true);
    Http::fake(['hooks.example.com/*' => Http::response(status: 204)]);
    $action = new Action(
        new ThreadId('slack', 'C1', 'T1'),
        'approve',
        new User('U123', 'Alice'),
        'order-123',
        '1700.1',
    );

    new DeliverActionCallback('https://hooks.example.com/approval', $action, 'delivery-123')->handle();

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
    $action = new Action(new ThreadId('slack', 'C1'), 'approve', new User('U1'));

    new DeliverActionCallback('http://127.0.0.1/callback', $action, 'delivery')->handle();
})->throws(InvalidActionCallbackException::class, 'HTTPS');

it('configures callback jobs for retries and a dedicated queue', function (): void {
    config()->set('converse.callbacks.tries', 4);
    config()->set('converse.callbacks.backoff', [5, 30]);
    config()->set('converse.callbacks.queue.connection', 'redis');
    config()->set('converse.callbacks.queue.name', 'callbacks');
    $job = new DeliverActionCallback('https://example.com', new Action(new ThreadId('slack', 'C1'), 'go', new User('U1')), 'delivery');

    expect($job->tries)->toBe(4)
        ->and($job->backoff)->toBe([5, 30])
        ->and($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('callbacks');
});

it('keeps callback jobs queueable', function (): void {
    Bus::fake();
    $action = new Action(new ThreadId('slack', 'C1'), 'go', new User('U1'));

    DeliverActionCallback::dispatch('https://example.com', $action, 'delivery');

    Bus::assertDispatched(DeliverActionCallback::class);
});

it('reuses one delivery id when a failed action is routed again', function (): void {
    Converse::fake();
    Bus::fake([DeliverActionCallback::class]);

    $threadId = new ThreadId('telegram', 'C1', 'T1');
    $card = Card::make('Deploy')->children(
        Actions::make(Button::make('go')->callbackUrl('https://hooks.example.com/deploy')),
    );

    app(CallbackRegistry::class)->register($card);

    $value = $card->children[0]->children[0]->value;
    $click = fn (string $id): Action => new Action(
        threadId: $threadId,
        actionId: 'go',
        user: new User('U1'),
        value: $value,
        id: $id,
    );

    Converse::bot('demo', FallbackHandler::class)->connection('telegram');

    FallbackHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    foreach (['CLICK-1', 'CLICK-1', 'CLICK-2'] as $id) {
        try {
            Converse::incoming('demo', $click($id));
        } catch (RuntimeException) {
        }
    }

    $delivered = Bus::dispatched(DeliverActionCallback::class)
        ->map(fn (DeliverActionCallback $job): string => $job->deliveryId);

    expect($delivered)->toHaveCount(3)
        ->and($delivered[0])->toBe($delivered[1])
        ->and($delivered[2])->not->toBe($delivered[0]);
});
