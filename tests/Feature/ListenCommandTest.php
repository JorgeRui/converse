<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function (): void {
    Bus::fake([HandleInboundEvent::class]);

    config()->set('converse.connections.telegram.token', 'test-token');
});

it('dispatches the events it listens for', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response([
        'ok' => true,
        'result' => [payload('telegram/message')],
    ])]);

    Converse::bot('demo')->connection('telegram');

    $this->artisan('converse:listen demo --once')->assertSuccessful();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->bot === 'demo'
            && $job->chatConnection === 'telegram'
            && $job->payload['update_id'] === 100001,
    );
});

it('honors the configured Telegram long-poll window', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    config()->set('converse.connections.telegram.poll_timeout', 5);

    Converse::bot('demo')->connection('telegram');

    $this->artisan('converse:listen demo --once')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request['timeout'] === 5);
});

it('rejects a listen duration that is not a duration', function (): void {
    Converse::bot('demo')->connection('telegram');

    $this->artisan('converse:listen demo --for=soon')->assertFailed();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('reports bots with no connection that can listen', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-token');

    Converse::bot('demo')->connection('slack');

    $this->artisan('converse:listen demo')->assertFailed();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});
