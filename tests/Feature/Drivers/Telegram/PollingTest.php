<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('opts in to reaction updates when polling, which Telegram excludes by default', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->driver->updates(0, 1);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'getUpdates')
        && in_array('message_reaction', $request['allowed_updates'], true));
});

it('includes channel posts when polling', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->driver->updates(0, 1);

    Http::assertSent(fn ($request): bool => in_array('channel_post', $request['allowed_updates'], true));
});
