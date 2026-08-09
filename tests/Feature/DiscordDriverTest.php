<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Command;
use Laravel\Converse\Drivers\Discord\ModalRenderer;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\ModalSubmission;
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
    $modal = Request::create('/converse/demo', 'POST', ['type' => 5]);

    expect($this->driver->respond($ping)?->getContent())->toBe('{"type":1}')
        ->and($this->driver->respond($command)?->getContent())->toBe('{"type":5}')
        ->and($this->driver->respond($component)?->getContent())->toBe('{"type":6}')
        ->and($this->driver->respond($modal)?->getContent())->toBe('{"type":5}');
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

it('opens action-triggered Discord modals inline', function () {
    $request = Request::create('/converse/demo', 'POST', payload('discord/component'));
    $trigger = $this->driver->modalTrigger($request);
    $response = $this->driver->openModal(
        $trigger,
        Modal::make('feedback', 'Feedback')
            ->metadata('ticket-42')
            ->inputs(TextInput::make('comment', 'Comment')),
    );
    $payload = json_decode($response->getContent(), true);

    [, , , , $messageId] = ModalRenderer::decodeRouting($payload['data']['custom_id']);

    expect($payload['type'])->toBe(9)
        ->and($payload['data']['title'])->toBe('Feedback')
        ->and($payload['data']['components'][0]['component']['custom_id'])->toBe('comment')
        ->and($messageId)->toBe('m1');
});

it('opens command-triggered Discord modals without retaining the interaction token', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm5'])]);
    $request = Request::create('/converse/demo', 'POST', payload('discord/command'));
    $trigger = $this->driver->modalTrigger($request);
    $response = $this->driver->openModal($trigger, Modal::make('feedback', 'Feedback'));
    $payload = json_decode($response->getContent(), true);
    [, , , $deferResponse] = ModalRenderer::decodeRouting($payload['data']['custom_id']);

    $this->driver->send(new ThreadId('discord', 'CH1'), 'Unrelated');

    expect($deferResponse)->toBeTrue();
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'interaction-token'));
});

it('normalizes Discord modal submissions', function () {
    [$event] = iterator_to_array($this->driver->events(payload('discord/modal_submit')));
    $response = $this->driver->respondToModal($event);

    expect($event)->toBeInstanceOf(ModalSubmission::class)
        ->and($event->modalId)->toBe('feedback')
        ->and($event->threadId->channel)->toBe('CH1')
        ->and($event->metadata)->toBe('ticket-42')
        ->and($event->values)->toBe(['comment' => 'Needs more detail', 'priority' => 'high'])
        ->and($event->id)->toBe('1234567892')
        ->and($response->getContent())->toBe('{"type":6}');
});

it('defers command-originated Discord modal submissions', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm6'])]);
    $payload = payload('discord/modal_submit');
    $payload['data']['custom_id'] = ModalRenderer::render(
        Modal::make('feedback', 'Feedback')->metadata('ticket-42'),
        new ThreadId('discord', 'CH1'),
        deferResponse: true,
    )['custom_id'];
    [$event] = iterator_to_array($this->driver->events($payload));

    $response = $this->driver->respondToModal($event);
    $this->driver->send($event->threadId, 'Feedback received');

    expect($response->getContent())->toBe('{"type":5}');
    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token-3/messages/@original'));
});

it('does not retain a deferred modal token while acknowledging the webhook', function () {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm7'])]);
    $payload = payload('discord/modal_submit');
    $payload['data']['custom_id'] = ModalRenderer::render(
        Modal::make('feedback', 'Feedback'),
        new ThreadId('discord', 'CH1'),
        deferResponse: true,
    )['custom_id'];

    $this->driver->modalEvent(Request::create('/converse/demo', 'POST', $payload));
    $this->driver->send(new ThreadId('discord', 'CH1'), 'Unrelated');

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'interaction-token-3'));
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
