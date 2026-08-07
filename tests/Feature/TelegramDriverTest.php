<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\State\ConversationStore;

beforeEach(function () {
    config()->set('converse.connections.telegram.token', 'test-token');
    config()->set('converse.connections.telegram.username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('normalizes a private message into a direct message event', function () {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/message')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('Hello there')
        ->and($event->isDirectMessage)->toBeTrue()
        ->and($event->author->name)->toBe('Jane Doe')
        ->and($event->author->username)->toBe('janedoe')
        ->and($event->key->channel)->toBe('12345')
        ->and($event->id)->toBe('100001');
});

it('detects messages that mention the configured bot username', function () {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @converse_bot';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue();
});

it('normalizes a bot command into a command event', function () {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production');
});

it('normalizes a callback query into an action and answers it', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->key->channel)->toBe('-1002001')
        ->and($event->messageId)->toBe('60');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'answerCallbackQuery')
        && $request['callback_query_id'] === '4382bfdwdsb323b2d9');
});

it('sends messages with Markdown and records them in history', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    $key = new ConversationKey('telegram', '12345');

    $sent = $this->driver->send($key, 'Hello **you**');

    expect($sent->id)->toBe('7');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'bottest-token/sendMessage')
        && $request['chat_id'] === '12345'
        && $request['text'] === 'Hello **you**'
        && $request['parse_mode'] === 'Markdown');

    $history = iterator_to_array($this->driver->messages($key));

    expect($history)->toHaveCount(1)
        ->and($history[0]->author->isBot)->toBeTrue();
});

it('falls back to plain text when Telegram rejects the Markdown', function () {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => 'Bad Request: can\'t parse entities'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 8]]),
    ]);

    $sent = $this->driver->send(new ConversationKey('telegram', '12345'), 'broken **markdown');

    expect($sent->id)->toBe('8');
});

it('renders cards as inline keyboards', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    $this->driver->send(
        new ConversationKey('telegram', '12345'),
        Card::make('Hi')->actions(Button::make('go')->label('Go')),
    );

    Http::assertSent(fn ($request) => isset($request['reply_markup']['inline_keyboard']));
});

it('accumulates inbound messages into cache-backed history', function () {
    iterator_to_array($this->driver->events(payload('telegram/message')));

    $key = new ConversationKey('telegram', '12345');

    expect(iterator_to_array($this->driver->messages($key)))->toHaveCount(1);
});

it('opts in to reaction updates when polling, which Telegram excludes by default', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->driver->updates(0, 1);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'getUpdates')
        && in_array('message_reaction', $request['allowed_updates'], true));
});

it('verifies the webhook secret with a timing-safe comparison', function () {
    $driver = new TelegramDriver(
        ['name' => 'telegram', 'webhook_secret' => 'shh'],
        app(ConversationStore::class),
    );

    $good = Request::create('/converse/demo', 'POST');
    $good->headers->set('X-Telegram-Bot-Api-Secret-Token', 'shh');

    expect($driver->verify($good))->toBeTrue()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});
