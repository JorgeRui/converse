<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function () {
    Bus::fake([HandleInboundEvent::class]);
});

it('rejects webhooks for unknown bots', function () {
    $this->postJson('/converse/nope', [])->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks that fail verification', function () {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo', payload('telegram/message'))->assertUnauthorized();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('acknowledges verified webhooks and queues the payload', function () {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'expected',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->bot === 'demo'
            && $job->chatConnection === 'telegram'
            && $job->payload['update_id'] === 100001,
    );
});

it('routes each platform of a multi-driver bot through its own webhook URL', function () {
    Converse::bot('demo')->connection(['slack', 'telegram']);

    $this->postJson('/converse/demo/telegram', payload('telegram/message'))->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->chatConnection === 'telegram',
    );
});

it('identifies the sending platform when the driver is left out of the URL', function () {
    Converse::bot('demo')->connection(['slack', 'telegram', 'discord']);

    $this->postJson('/converse/demo', payload('telegram/message'))->assertNoContent();

    $this->postJson('/converse/demo', payload('slack/app_mention'), [
        'X-Slack-Signature' => 'v0=whatever',
    ])->assertUnauthorized();

    $this->postJson('/converse/demo', payload('discord/command'), [
        'X-Signature-Ed25519' => 'deadbeef',
    ])->assertUnauthorized();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job) => $job->chatConnection === 'telegram',
    );
});

it('rejects webhooks it cannot attribute to one of the bot connections', function () {
    Converse::bot('demo')->connection(['slack', 'discord']);

    $this->postJson('/converse/demo', ['not' => 'a known platform'])->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks for a connection the bot is not bound to', function () {
    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/slack', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('dispatches the job onto the configured connection and queue', function () {
    config()->set('converse.queue.connection', 'redis');
    config()->set('converse.queue.queue', 'bots');

    $job = new HandleInboundEvent('demo', 'telegram', []);

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('bots');
});
