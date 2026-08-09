<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Command;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

function signedDiscordRequest(string $content, string $secretKey, string $timestamp = '1700000000'): Request
{
    $request = Request::create('/converse/demo', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $content);

    $request->headers->set('X-Signature-Timestamp', $timestamp);
    $request->headers->set('X-Signature-Ed25519', bin2hex(sodium_crypto_sign_detached($timestamp.$content, $secretKey)));

    return $request;
}

beforeEach(function () {
    $keypair = sodium_crypto_sign_keypair();

    $this->secretKey = sodium_crypto_sign_secretkey($keypair);

    config()->set('converse.connections.discord.bot_token', 'discord-token');
    config()->set('converse.connections.discord.application_id', 'app-1');
    config()->set('converse.connections.discord.public_key', bin2hex(sodium_crypto_sign_publickey($keypair)));

    $this->driver = Converse::connection('discord');
});

it('verifies Ed25519 signatures', function () {
    $content = (string) json_encode(payload('discord/command'));

    expect($this->driver->verify(signedDiscordRequest($content, $this->secretKey)))->toBeTrue();

    $tampered = signedDiscordRequest($content, $this->secretKey);
    $tampered->headers->set('X-Signature-Ed25519', bin2hex(str_repeat('a', 64)));

    expect($this->driver->verify($tampered))->toBeFalse();

    $garbage = signedDiscordRequest($content, $this->secretKey);
    $garbage->headers->set('X-Signature-Ed25519', 'not-hex');

    expect($this->driver->verify($garbage))->toBeFalse();
});

it('rejects requests missing their signature headers', function () {
    $content = (string) json_encode(payload('discord/command'));

    $unsigned = Request::create('/converse/demo', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

    $withoutSignature = signedDiscordRequest($content, $this->secretKey);
    $withoutSignature->headers->remove('X-Signature-Ed25519');

    $withoutTimestamp = signedDiscordRequest($content, $this->secretKey);
    $withoutTimestamp->headers->remove('X-Signature-Timestamp');

    expect($this->driver->verify($unsigned))->toBeFalse()
        ->and($this->driver->verify($withoutSignature))->toBeFalse()
        ->and($this->driver->verify($withoutTimestamp))->toBeFalse();
});

it('answers pings and defers interactions inline', function () {
    $ping = Request::create('/converse/demo', 'POST', ['type' => 1]);
    $command = Request::create('/converse/demo', 'POST', ['type' => 2]);
    $component = Request::create('/converse/demo', 'POST', ['type' => 3]);

    expect($this->driver->respond($ping)?->getContent())->toBe('{"type":1}')
        ->and($this->driver->respond($command)?->getContent())->toBe('{"type":5}')
        ->and($this->driver->respond($component)?->getContent())->toBe('{"type":6}');
});

it('normalizes slash command interactions', function () {
    [$event] = iterator_to_array($this->driver->events(payload('discord/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production')
        ->and($event->author->username)->toBe('jane')
        ->and($event->threadId->channel)->toBe('CH1');
});

it('normalizes component interactions into actions', function () {
    [$event] = iterator_to_array($this->driver->events(payload('discord/component')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->messageId)->toBe('m1');
});

it('resolves a deferred command via the interaction follow-up webhook', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm2', 'channel_id' => 'CH1'])]);

    iterator_to_array($this->driver->events(payload('discord/command')));

    $threadId = new ThreadId('discord', 'CH1');

    $first = $this->driver->send($threadId, 'Deploy status: green');
    $second = $this->driver->send($threadId, 'Anything else?');

    expect($first->id)->toBe('m2');

    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token/messages/@original'));

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages')
        && $request['content'] === 'Anything else?');
});

it('does not carry a deferred interaction token into the next event', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm4'])]);

    // A command whose handler never replied leaves the interaction unresolved.
    iterator_to_array($this->driver->events(payload('discord/command')));

    iterator_to_array($this->driver->events(payload('discord/component')));

    $this->driver->send(new ThreadId('discord', 'CH1'), 'Hello');

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages'));

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'interaction-token'));
});

it('sends channel messages with the bot token', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);

    $sent = $this->driver->send(new ThreadId('discord', 'CH1'), 'Hello');

    expect($sent->id)->toBe('m3');

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bot discord-token')
        && str_contains($request->url(), 'channels/CH1/messages'));
});

it('clears obsolete Discord card content and actions when editing', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3');

    $this->driver->edit($message, 'Resolved');

    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && $request['content'] === 'Resolved'
        && $request['embeds'] === []
        && $request['components'] === []);
});

it('deletes messages and removes Discord reactions', function () {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3');

    $this->driver->delete($message);
    $this->driver->removeReaction($message, Emoji::ThumbsUp);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/channels/CH1/messages/m3'));
    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/channels/CH1/messages/m3/reactions/%F0%9F%91%8D/@me'));
});

it('normalizes Discord embed cards into readable history', function () {
    Http::fake(['discord.com/*' => Http::response([[
        'id' => 'm-card',
        'content' => '',
        'author' => ['id' => 'bot', 'username' => 'support', 'bot' => true],
        'embeds' => [[
            'title' => 'Refund request',
            'description' => 'Review required',
            'fields' => [['name' => 'Customer', 'value' => 'Jane']],
        ]],
    ]])]);

    [$message] = iterator_to_array($this->driver->messages(new ThreadId('discord', 'CH1')));

    expect($message->text)->toBe("Refund request\n\nReview required\n\nCustomer: Jane");
});

it('paginates Discord history from oldest to newest', function () {
    $firstPage = collect(range(101, 2))
        ->map(fn (int $id): array => [
            'id' => (string) $id,
            'content' => "message {$id}",
            'author' => ['id' => 'U1'],
        ])
        ->all();

    Http::fake(fn ($request) => Http::response(($request->data()['before'] ?? null) === '2' ? [[
        'id' => '1',
        'content' => 'message 1',
        'author' => ['id' => 'U1'],
    ]] : $firstPage));

    $threadId = new ThreadId('discord', 'CH1');
    $messages = iterator_to_array($this->driver->messages($threadId));
    $allMessages = iterator_to_array($this->driver->allMessages($threadId));

    expect($messages)->toHaveCount(101)
        ->and($messages[0]->id)->toBe('101')
        ->and($messages[100]->id)->toBe('1')
        ->and($allMessages[0]->id)->toBe('1')
        ->and($allMessages[100]->id)->toBe('101');

    Http::assertSentCount(4);
});

it('opens a direct message channel', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'DM1', 'type' => 1])]);

    $thread = Converse::sendDirectMessage('discord', 'U123');

    expect($thread->threadId->channel)->toBe('DM1')
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/users/@me/channels')
        && $request['recipient_id'] === 'U123');
});

it('does not resolve a channel interaction with a direct message', function () {
    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/users/@me/channels')) {
            return Http::response(['id' => 'DM1', 'type' => 1]);
        }

        return Http::response(['id' => 'm1']);
    });

    iterator_to_array($this->driver->events(payload('discord/command')));

    Converse::sendDirectMessage('discord', 'U123')->send('Private');
    $this->driver->send(new ThreadId('discord', 'CH1'), 'Public');

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/DM1/messages')
        && $request['content'] === 'Private');

    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token/messages/@original')
        && $request['content'] === 'Public');
});

it('sends text and attachments in a single multipart message', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => '999'])]);

    $sent = Converse::thread('discord', 'C1')->send('Here is the report.', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    expect($sent->id)->toBe('999');

    Http::assertSent(fn ($request) => str_contains($request->body(), 'name="files[0]"')
        && str_contains($request->body(), 'pdf-bytes')
        && str_contains($request->body(), 'Here is the report.'));
});
