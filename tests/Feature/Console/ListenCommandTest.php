<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function (): void {
    Bus::fake([HandleInboundEvent::class]);

    config()->set('converse.connections.telegram.bot_token', 'test-token');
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

it('reports unknown bots without registering them', function (): void {
    $this->artisan('converse:listen missing --once')
        ->expectsOutputToContain('Bot [missing] is not registered.')
        ->assertFailed();

    expect(Converse::has('missing'))->toBeFalse();
});

it('requires a connection when several bot connections can listen', function (): void {
    config()->set('converse.connections.telegram-hr', [
        'driver' => 'telegram',
        'bot_token' => 'hr-token',
        'poll_timeout' => 5,
    ]);
    Converse::bot('demo')->connection('telegram', 'telegram-hr');
    Http::fake();

    $this->artisan('converse:listen demo --once')->assertFailed();

    Http::assertNothingSent();
});

it('listens on the selected connection', function (): void {
    config()->set('converse.connections.telegram-hr', [
        'driver' => 'telegram',
        'bot_token' => 'hr-token',
        'poll_timeout' => 5,
    ]);
    Converse::bot('demo')->connection('telegram', 'telegram-hr');
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->artisan('converse:listen demo telegram-hr --once')->assertSuccessful();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'bothr-token'));
});

it('persists and confirms Telegram polling offsets', function (): void {
    $offsets = [];
    $responses = [
        ['ok' => true, 'result' => [payload('telegram/message')]],
        ['ok' => true, 'result' => []],
        ['ok' => true, 'result' => []],
    ];
    Http::fake(function ($request) use (&$offsets, &$responses) {
        $offsets[] = $request['offset'];

        return Http::response(array_shift($responses));
    });
    Converse::bot('demo')->connection('telegram');

    $this->artisan('converse:listen demo --once')->assertSuccessful();
    $this->artisan('converse:listen demo --once')->assertSuccessful();

    expect($offsets)->toBe([0, 100002, 100002]);
    Bus::assertDispatchedTimes(HandleInboundEvent::class, 1);
});

it('discovers the only listening connection when no bot is given', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response([
        'ok' => true,
        'result' => [payload('telegram/message')],
    ])]);

    Converse::bot('demo')->connection('telegram');

    $this->artisan('converse:listen --once')->assertSuccessful();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->bot === 'demo' && $job->chatConnection === 'telegram',
    );
});

it('reports that no registered bot connection can listen when no bot is given', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-token');

    Converse::bot('demo')->connection('slack');

    $this->artisan('converse:listen')
        ->expectsOutputToContain('No registered bot connections can listen for events.')
        ->assertFailed();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('lists a dedicated command per listener when several are registered', function (): void {
    config()->set('converse.connections.telegram-hr', ['driver' => 'telegram', 'bot_token' => 'hr-token']);
    Converse::bot('demo')->connection('telegram');
    Converse::bot('hr')->connection('telegram-hr');
    Http::fake();

    $this->artisan('converse:listen')
        ->expectsOutputToContain('converse:listen demo telegram')
        ->expectsOutputToContain('converse:listen hr telegram-hr')
        ->assertFailed();

    Http::assertNothingSent();
});
