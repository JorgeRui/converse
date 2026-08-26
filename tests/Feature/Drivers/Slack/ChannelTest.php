<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('fetches channel information including the member count', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => [
        'id' => 'C123',
        'name' => 'general',
        'is_im' => false,
        'num_members' => 42,
    ]])]);

    $info = $this->driver->channelInfo(new ChannelId('slack', 'C123'));

    expect($info->name)->toBe('general')
        ->and($info->isDirectMessage)->toBeFalse()
        ->and($info->memberCount)->toBe(42);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.info')
        && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
        && $request['channel'] === 'C123'
        && $request['include_num_members'] === true);
});

it('renders Slack user mentions', function (): void {
    expect($this->driver->mention('U123'))->toBe('<@U123>')
        ->and($this->driver->mention(new Author('U456', 'Jane')))->toBe('<@U456>');
});
