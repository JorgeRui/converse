<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.webhook_secret', 'webhook-secret');
    config()->set('converse.connections.whatsapp.phone_number_id', 'PHONE1');

    $this->driver = Converse::connection('whatsapp');
});

it('sends text, markdown, cards, and reactions through the Graph API', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response([
        'messaging_product' => 'whatsapp',
        'messages' => [['id' => 'wamid.sent-1']],
    ])]);
    $threadId = new ThreadId('whatsapp', '15551234567');

    $sent = $this->driver->send($threadId, 'Hello');
    $this->driver->send($threadId, Markdown::make('**Important**'));
    $this->driver->send($threadId, Card::make('Approve?')->children(Actions::make(
        Button::make('approve')->label('Approve')->value('1042'),
    )));
    $this->driver->react($sent, Emoji::ThumbsUp);
    $this->driver->removeReaction($sent, Emoji::ThumbsUp);

    expect($sent->id)->toBe('wamid.sent-1');
    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer access-token')
        && str_ends_with($request->url(), '/v25.0/PHONE1/messages')
        && $request['to'] === '15551234567'
        && ($request['text']['body'] ?? null) === 'Hello');
    Http::assertSent(fn ($request): bool => ($request['text']['body'] ?? null) === '*Important*');
    Http::assertSent(fn ($request): bool => ($request['interactive']['action']['buttons'][0]['reply']['id'] ?? null) === 'approve|1042');
    Http::assertSent(fn ($request): bool => ($request['reaction']['emoji'] ?? null) === '👍');
    Http::assertSent(fn ($request): bool => isset($request['reaction']) && $request['reaction']['emoji'] === '');
});

it('opens direct messages and buffers streams into one message', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.sent-2']]])]);

    $thread = Converse::sendDirectMessage('whatsapp', '15551234567');
    $sent = $this->driver->stream($thread->threadId, ['Hello', ' world']);

    expect($thread->threadId->channel)->toBe('15551234567')
        ->and($thread->isDirectMessage())->toBeTrue()
        ->and($sent->id)->toBe('wamid.sent-2');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['text']['body'] === 'Hello world');
});

it('does not send an empty buffered stream', function (): void {
    Http::fake();

    $sent = $this->driver->stream(new ThreadId('whatsapp', '15551234567'), []);

    expect($sent->id)->toBeEmpty();
    Http::assertNothingSent();
});

it('sends typing indicators with inbound message context', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response([])]);
    [$event] = iterator_to_array($this->driver->events(payload('whatsapp/message')));

    $event->thread()->typing();

    Http::assertSent(fn ($request): bool => ($request['message_id'] ?? null) === 'wamid.message-1'
        && ($request['typing_indicator']['type'] ?? null) === 'text');
});

it('does not send a typing indicator without inbound message context', function (): void {
    Http::fake();

    Converse::threadFor(new ThreadId('whatsapp', '15551234567'))->typing();

    Http::assertNothingSent();
});

it('splits text at the WhatsApp message limit', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.sent-3']]])]);

    $sent = $this->driver->send(new ThreadId('whatsapp', '15551234567'), str_repeat('a', 4097));

    expect($sent->id)->toBe('wamid.sent-3');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => mb_strlen($request['text']['body']) === 4096);
    Http::assertSent(fn ($request): bool => $request['text']['body'] === 'a');
});

it('sends approved templates and read receipts', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['messages' => [['id' => 'wamid.template-1']]])
        ->push([], 200)]);
    $threadId = new ThreadId('whatsapp', '15551234567');

    $sent = $this->driver->sendTemplate($threadId, 'appointment_reminder', 'en', [[
        'type' => 'body',
        'parameters' => [['type' => 'text', 'text' => 'Tomorrow at 2pm']],
    ]]);
    $this->driver->markAsRead('wamid.inbound-1');

    expect($sent->id)->toBe('wamid.template-1');
    Http::assertSent(fn ($request): bool => ($request['template']['name'] ?? null) === 'appointment_reminder'
        && ($request['template']['language']['code'] ?? null) === 'en');
    Http::assertSent(fn ($request): bool => ($request['status'] ?? null) === 'read'
        && ($request['message_id'] ?? null) === 'wamid.inbound-1');
});

it('reports that WhatsApp messages cannot be edited', function (): void {
    $threadId = new ThreadId('whatsapp', '15551234567');

    Converse::threadFor($threadId)->edit(new SentMessage($threadId, 'wamid.1'), 'Updated');
})->throws(RuntimeException::class, 'does not support editing');
