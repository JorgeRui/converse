<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('verifies the webhook secret with a timing-safe comparison', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram', 'webhook_secret' => 'shh'], app(ThreadCoordinator::class));

    $good = Request::create('/converse/demo', 'POST');
    $good->headers->set('X-Telegram-Bot-Api-Secret-Token', 'shh');

    expect($driver->verify($good))->toBeTrue()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});

it('rejects webhooks when no secret is configured', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram'], app(ThreadCoordinator::class));

    expect($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});
