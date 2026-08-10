<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Discord\Gateway;

it('identifies after the hello frame', function (): void {
    $gateway = new Gateway('bot-token', 1024);

    $frames = $gateway->receive(['op' => 10, 'd' => ['heartbeat_interval' => 41250]]);

    expect($gateway->interval)->toBe(41250)
        ->and($frames[0]['op'])->toBe(Gateway::IDENTIFY)
        ->and($frames[0]['d']['token'])->toBe('bot-token')
        ->and($frames[0]['d']['intents'])->toBe(1024);
});

it('tracks the sequence and session so it can resume', function (): void {
    $gateway = new Gateway('bot-token');

    $gateway->receive(['op' => 10, 'd' => ['heartbeat_interval' => 41250]]);
    $gateway->receive([
        'op' => 0,
        's' => 7,
        't' => 'READY',
        'd' => ['session_id' => 'session-1', 'resume_gateway_url' => 'wss://resume.discord.gg'],
    ]);
    $gateway->receive(['op' => 0, 's' => 8, 't' => 'MESSAGE_CREATE', 'd' => []]);

    expect($gateway->heartbeat())->toBe(['op' => Gateway::HEARTBEAT, 'd' => 8])
        ->and($gateway->url())->toBe('wss://resume.discord.gg/?v=10&encoding=json');

    $frames = $gateway->receive(['op' => 10, 'd' => ['heartbeat_interval' => 41250]]);

    expect($frames[0]['op'])->toBe(Gateway::RESUME)
        ->and($frames[0]['d'])->toBe(['token' => 'bot-token', 'session_id' => 'session-1', 'seq' => 8]);
});

it('reconnects with the session intact when Discord asks it to', function (): void {
    $gateway = new Gateway('bot-token');

    $gateway->receive(['op' => 10, 'd' => ['heartbeat_interval' => 41250]]);
    $gateway->receive(['op' => 0, 's' => 3, 't' => 'READY', 'd' => ['session_id' => 'session-1']]);
    $gateway->receive(['op' => 7]);

    expect($gateway->reconnect)->toBeTrue()
        ->and($gateway->session)->toBe('session-1')
        ->and($gateway->sequence)->toBe(3);
});

it('starts a new session when Discord invalidates the old one', function (): void {
    $gateway = new Gateway('bot-token');

    $gateway->receive(['op' => 0, 's' => 3, 't' => 'READY', 'd' => ['session_id' => 'session-1']]);
    $gateway->receive(['op' => 9, 'd' => false]);

    expect($gateway->reconnect)->toBeTrue()
        ->and($gateway->session)->toBeNull()
        ->and($gateway->sequence)->toBeNull()
        ->and($gateway->url())->toBe(Gateway::URL);

    expect($gateway->receive(['op' => 10, 'd' => ['heartbeat_interval' => 41250]])[0]['op'])->toBe(Gateway::IDENTIFY);
});

it('answers heartbeat requests immediately', function (): void {
    $gateway = new Gateway('bot-token');

    $gateway->receive(['op' => 0, 's' => 11, 't' => 'MESSAGE_CREATE', 'd' => []]);

    expect($gateway->receive(['op' => 1]))->toBe([['op' => Gateway::HEARTBEAT, 'd' => 11]]);
});

it('tracks heartbeat acknowledgements', function (): void {
    $gateway = new Gateway('bot-token');

    expect($gateway->heartbeatAcknowledged())->toBeTrue();

    $gateway->heartbeat();

    expect($gateway->heartbeatAcknowledged())->toBeFalse();

    $gateway->receive(['op' => Gateway::HEARTBEAT_ACK]);

    expect($gateway->heartbeatAcknowledged())->toBeTrue();
});

it('scopes event ids to the Gateway session', function (): void {
    $gateway = new Gateway('bot-token');
    $gateway->receive([
        'op' => Gateway::DISPATCH,
        's' => 1,
        't' => 'READY',
        'd' => ['session_id' => 'session-1'],
    ]);

    expect($gateway->eventId(['s' => 42]))->toBe('session-1:42')
        ->and($gateway->eventId([]))->toBeNull();
});

it('only queues the dispatch frames Converse understands', function (): void {
    $gateway = new Gateway('bot-token');

    expect($gateway->dispatchable(['op' => 0, 't' => 'MESSAGE_CREATE']))->toBeTrue()
        ->and($gateway->dispatchable(['op' => 0, 't' => 'MESSAGE_REACTION_REMOVE']))->toBeTrue()
        ->and($gateway->dispatchable(['op' => 0, 't' => 'TYPING_START']))->toBeFalse()
        ->and($gateway->dispatchable(['op' => 0, 't' => 'READY']))->toBeFalse()
        ->and($gateway->dispatchable(['op' => 11]))->toBeFalse();
});
