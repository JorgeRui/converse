<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('posts messages into the thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $sent = $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), 'Hello');

    expect($sent->id)->toBe('1700.1');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage')
        && $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['text'] === 'Hello');
});

it('opens a direct message thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']])]);

    $thread = Converse::sendDirectMessage('slack', new User('U123'));

    expect($thread->threadId()->channel)->toBe('D123')
        ->and($thread->threadId()->thread)->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/conversations.open')
        && $request['users'] === 'U123');
});

it('posts cards as Block Kit with a fallback text', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);

    $this->driver->send(
        new ThreadId('slack', 'C123'),
        Card::make('Hi')->children(Actions::make(Button::make('go')->label('Go'))),
    );

    Http::assertSent(fn ($request): bool => isset($request['blocks']) && $request['text'] === 'Hi');
});

it('does not let raw Slack cards override transport routing', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);
    $card = Card::make('Safe')->raw('slack', [
        'channel' => 'C-OTHER',
        'thread_ts' => 'other-thread',
        'blocks' => [['type' => 'divider']],
    ]);

    $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0');

    $this->driver->send(new ThreadId('slack', 'C123'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && ! isset($request['thread_ts']));
});

it('reacts with Slack shortcodes', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->react(new SentMessage(new ThreadId('slack', 'C123'), '1700.0'), Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.add')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('deletes messages and removes Slack reactions', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $message = new SentMessage(new ThreadId('slack', 'C123'), '1700.0');

    $this->driver->delete($message);
    $this->driver->removeReaction($message, Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.delete')
        && $request['channel'] === 'C123'
        && $request['ts'] === '1700.0');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.remove')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('sets an assistant status while typing in a thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->typing(new ThreadId('slack', 'C123', '1700.0'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['channel_id'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['status'] === 'is thinking...');
});

it('does not set an assistant status without a thread', function (): void {
    Http::fake();

    $this->driver->typing(new ThreadId('slack', 'C123'));

    Http::assertNothingSent();
});

it('throws when Slack reports an API error', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);

    $this->driver->send(new ThreadId('slack', 'nope'), 'Hello');
})->throws(DriverException::class, 'channel_not_found');
