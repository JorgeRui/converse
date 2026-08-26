<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('verifies the webhook secret with a timing-safe comparison', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram', 'driver' => 'telegram', 'webhook_secret' => 'shh']);

    $good = Request::create('/converse/demo', 'POST');
    $good->headers->set('X-Telegram-Bot-Api-Secret-Token', 'shh');

    $wrong = Request::create('/converse/demo', 'POST');
    $wrong->headers->set('X-Telegram-Bot-Api-Secret-Token', 'nope');

    expect($driver->verify($good))->toBeTrue()
        ->and($driver->verify($wrong))->toBeFalse()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});

it('rejects webhooks when no secret is configured', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram', 'driver' => 'telegram']);

    $request = Request::create('/converse/demo', 'POST');
    $request->headers->set('X-Telegram-Bot-Api-Secret-Token', '');

    expect($driver->verify($request))->toBeFalse()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});
