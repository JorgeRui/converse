<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\ThreadId;

function signedWhatsAppRequest(array $payload, string $secret = 'app-secret'): Request
{
    $content = (string) json_encode($payload);
    $request = Request::create('/converse/demo/whatsapp', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    $request->headers->set('X-Hub-Signature-256', 'sha256='.hash_hmac('sha256', $content, $secret));

    return $request;
}

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.verify_token', 'verify-token');
    config()->set('converse.connections.whatsapp.phone_number_id', 'PHONE1');

    $this->driver = Converse::connection('whatsapp');
});

it('ignores malformed webhook envelopes and event identities', function (): void {
    $payload = payload('whatsapp/message');
    $message = $payload['entry'][0]['changes'][0]['value']['messages'][0];

    $payload['entry'][] = 'invalid';
    $payload['entry'][0]['changes'][] = 'invalid';
    $payload['entry'][0]['changes'][0]['value']['messages'] = [
        array_diff_key($message, ['from' => true]),
        array_diff_key($message, ['id' => true]),
        array_diff_key($message, ['type' => true]),
    ];

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
});

it('ignores malformed interactive and reaction identifiers', function (): void {
    $payload = payload('whatsapp/message');
    $message = $payload['entry'][0]['changes'][0]['value']['messages'][0];

    $interactive = array_replace($message, [
        'type' => 'interactive',
        'interactive' => ['button_reply' => ['title' => 'Approve']],
    ]);
    $reaction = array_replace($message, [
        'type' => 'reaction',
        'reaction' => ['emoji' => '👍'],
    ]);
    $payload['entry'][0]['changes'][0]['value']['messages'] = [$interactive, $reaction];

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
});

it('verifies webhook challenges and signed payloads', function (): void {
    $challenge = Request::create('/converse/demo/whatsapp', 'GET', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'verify-token',
        'hub.challenge' => 'challenge-1',
    ]);
    $invalid = Request::create('/converse/demo/whatsapp', 'GET', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'wrong-token',
    ]);
    $signed = signedWhatsAppRequest(payload('whatsapp/message'));
    $signed->headers->set('X-Hub-Signature-256', 'sha256=invalid');

    expect($this->driver->verify($challenge))->toBeTrue()
        ->and($this->driver->respond($challenge)?->getContent())->toBe('challenge-1')
        ->and($this->driver->verify($invalid))->toBeFalse()
        ->and($this->driver->verify(signedWhatsAppRequest(payload('whatsapp/message'))))->toBeTrue()
        ->and($this->driver->verify($signed))->toBeFalse();
});

it('normalizes direct messages and matches contacts by WhatsApp ID', function (): void {
    $payload = payload('whatsapp/message');
    array_unshift($payload['entry'][0]['changes'][0]['value']['contacts'], [
        'profile' => ['name' => 'Wrong Contact'],
        'wa_id' => '15559999999',
    ]);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('Hello there')
        ->and($event->author->id)->toBe('15551234567')
        ->and($event->author->name)->toBe('Jane Doe')
        ->and($event->threadId->channel)->toBe('15551234567')
        ->and($event->isDirectMessage)->toBeTrue()
        ->and($event->id)->toBe('wamid.message-1')
        ->and($event->sentAt?->getTimestamp())->toBe(1700000000);
});

it('ignores webhook changes for another business phone number', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'PHONE2';

    expect(iterator_to_array($this->driver->events($payload)))->toBe([]);
});

it('processes matching changes while ignoring other business phone numbers', function (): void {
    $payload = payload('whatsapp/message');
    $other = $payload['entry'][0]['changes'][0];
    $other['value']['metadata']['phone_number_id'] = 'PHONE2';
    array_unshift($payload['entry'][0]['changes'], $other);

    expect(iterator_to_array($this->driver->events($payload)))->toHaveCount(1);
});

it('normalizes shared locations', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.location-1',
        'timestamp' => '1700000001',
        'type' => 'location',
        'location' => [
            'name' => 'Laravel HQ',
            'address' => '1 Framework Way',
            'latitude' => 40.7128,
            'longitude' => -74.006,
        ],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBe("Laravel HQ\n1 Framework Way\nhttps://maps.google.com/?q=40.7128,-74.006");
});

it('normalizes media as lazy attachments', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.image-1',
        'timestamp' => '1700000001',
        'type' => 'image',
        'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'Receipt'],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBe('Receipt')
        ->and($event->attachments)->toHaveCount(1)
        ->and($event->attachments[0]->mimeType)->toBe('image/jpeg');
});

it('recognizes voice notes within audio messages', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.voice-1',
        'timestamp' => '1700000001',
        'type' => 'audio',
        'audio' => ['id' => 'VOICE1', 'mime_type' => 'audio/ogg', 'voice' => true],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBe('[Voice message]')
        ->and($event->attachments)->toHaveCount(1);
});

it('normalizes interactive replies and reactions', function (): void {
    $payload = payload('whatsapp/message');
    $message = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
    $message = [
        'from' => '15551234567',
        'id' => 'wamid.action-1',
        'timestamp' => '1700000002',
        'type' => 'interactive',
        'context' => ['id' => 'wamid.original'],
        'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'approve|1042', 'title' => 'Approve']],
    ];

    [$action] = iterator_to_array($this->driver->events($payload));

    $message = [
        'from' => '15551234567',
        'id' => 'wamid.reaction-1',
        'timestamp' => '1700000003',
        'type' => 'reaction',
        'reaction' => ['message_id' => 'wamid.original'],
    ];

    [$reaction] = iterator_to_array($this->driver->events($payload));

    $message['reaction']['emoji'] = '👍';
    [$addition] = iterator_to_array($this->driver->events($payload));

    expect($action)->toBeInstanceOf(Action::class)
        ->and($action->actionId)->toBe('approve')
        ->and($action->value)->toBe('1042')
        ->and($action->messageId)->toBe('wamid.original')
        ->and($action->thread()->isDirectMessage())->toBeTrue()
        ->and($reaction)->toBeInstanceOf(Reaction::class)
        ->and($reaction->added)->toBeFalse()
        ->and($reaction->messageId)->toBe('wamid.original')
        ->and($reaction->id)->not->toBe($addition->id)
        ->and($reaction->thread()->isDirectMessage())->toBeTrue();
});

it('ignores unsupported interactive response types', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.flow-1',
        'timestamp' => '1700000002',
        'type' => 'interactive',
        'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['response_json' => '{}']],
    ];

    expect(iterator_to_array($this->driver->events($payload)))->toBe([]);
});

it('routes reaction additions and removals as distinct events', function (): void {
    ReactionHandler::$handled = [];
    Converse::bot('reactions', ReactionHandler::class)->connection('whatsapp');
    $payload = payload('whatsapp/message');
    $message = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
    $message = [
        'from' => '15551234567',
        'id' => 'wamid.reaction-1',
        'timestamp' => '1700000003',
        'type' => 'reaction',
        'reaction' => ['message_id' => 'wamid.original', 'emoji' => '👍'],
    ];
    [$addition] = iterator_to_array($this->driver->events($payload));
    unset($message['reaction']['emoji']);
    [$removal] = iterator_to_array($this->driver->events($payload));

    Converse::incoming('reactions', $addition);
    Converse::incoming('reactions', $removal);

    expect(ReactionHandler::$handled)->toHaveCount(2)
        ->and(ReactionHandler::$handled[0]->added)->toBeTrue()
        ->and(ReactionHandler::$handled[1]->added)->toBeFalse();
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

    expect($sent->id)->toBe('');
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

it('uploads outbound attachments and resolves inbound media URLs', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['id' => 'MEDIA2'])
        ->push(['messages' => [['id' => 'wamid.media-1']]])
        ->push(['url' => 'https://lookaside.fbsbx.com/media'])]);
    $threadId = new ThreadId('whatsapp', '15551234567');

    $sent = $this->driver->sendAttachments($threadId, '', [
        Attachment::fromContent('image-bytes', 'photo.jpg', 'image/jpeg'),
    ]);
    $media = $this->driver->attachment('MEDIA1');

    expect($sent->id)->toBe('wamid.media-1')
        ->and($media)->toBe([
            'url' => 'https://lookaside.fbsbx.com/media',
            'headers' => ['Authorization' => 'Bearer access-token'],
        ]);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/PHONE1/media')
        && str_contains($request->body(), 'image-bytes'));
    Http::assertSent(fn ($request): bool => ($request['image']['id'] ?? null) === 'MEDIA2');
});

it('uses captions and returns the final attachment message', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['id' => 'MEDIA1'])
        ->push(['messages' => [['id' => 'wamid.media-1']]])
        ->push(['id' => 'MEDIA2'])
        ->push(['messages' => [['id' => 'wamid.media-2']]])]);

    $sent = $this->driver->sendAttachments(new ThreadId('whatsapp', '15551234567'), Markdown::make('**Photos**'), [
        Attachment::fromContent('one', 'one.jpg', 'image/jpeg'),
        Attachment::fromContent('two', 'two.png', 'image/png'),
    ]);

    expect($sent->id)->toBe('wamid.media-2');
    Http::assertSent(fn ($request): bool => ($request['image']['caption'] ?? null) === '*Photos*');
});

it('sends oversized captions as text before media', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['messages' => [['id' => 'wamid.text']]])
        ->push(['id' => 'MEDIA1'])
        ->push(['messages' => [['id' => 'wamid.media']]])]);
    $text = str_repeat('a', 1025);

    $sent = $this->driver->sendAttachments(new ThreadId('whatsapp', '15551234567'), $text, [
        Attachment::fromContent('one', 'one.jpg', 'image/jpeg'),
    ]);

    expect($sent->id)->toBe('wamid.media');
    Http::assertSent(fn ($request): bool => ($request['text']['body'] ?? null) === $text);
    Http::assertSent(fn ($request): bool => isset($request['image']) && ! isset($request['image']['caption']));
});

it('sends audio text separately because audio does not support captions', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['messages' => [['id' => 'wamid.text']]])
        ->push(['id' => 'AUDIO1'])
        ->push(['messages' => [['id' => 'wamid.audio']]])]);

    $this->driver->sendAttachments(new ThreadId('whatsapp', '15551234567'), 'Listen', [
        Attachment::fromContent('audio', 'voice.ogg', 'audio/ogg'),
    ]);

    Http::assertSent(fn ($request): bool => ($request['text']['body'] ?? null) === 'Listen');
    Http::assertSent(fn ($request): bool => isset($request['audio']) && ! isset($request['audio']['caption']));
});

it('uses the first caption-capable attachment after non-captionable media', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['id' => 'AUDIO1'])
        ->push(['messages' => [['id' => 'wamid.audio']]])
        ->push(['id' => 'IMAGE1'])
        ->push(['messages' => [['id' => 'wamid.image']]])]);

    $sent = $this->driver->sendAttachments(new ThreadId('whatsapp', '15551234567'), 'Listen and look', [
        Attachment::fromContent('audio', 'voice.ogg', 'audio/ogg'),
        Attachment::fromContent('image', 'photo.jpg', 'image/jpeg'),
    ]);

    expect($sent->id)->toBe('wamid.image');
    Http::assertSent(fn ($request): bool => isset($request['audio']) && ! isset($request['audio']['caption']));
    Http::assertSent(fn ($request): bool => ($request['image']['caption'] ?? null) === 'Listen and look');
    Http::assertNotSent(fn ($request): bool => ($request['type'] ?? null) === 'text');
});

it('sends media before interactive cards', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['id' => 'MEDIA1'])
        ->push(['messages' => [['id' => 'wamid.media']]])
        ->push(['messages' => [['id' => 'wamid.card']]])]);

    $sent = $this->driver->sendAttachments(
        new ThreadId('whatsapp', '15551234567'),
        Card::make('Choose')->children(Actions::make(Button::make('confirm'))),
        [Attachment::fromContent('one', 'one.jpg', 'image/jpeg')],
    );
    $messageTypes = Http::recorded()
        ->filter(fn (array $record): bool => str_ends_with($record[0]->url(), '/messages'))
        ->map(fn (array $record): mixed => $record[0]['type'] ?? null)
        ->values()
        ->all();

    expect($sent->id)->toBe('wamid.card')
        ->and($messageTypes)->toBe(['image', 'interactive']);
});

it('maps WebP images to stickers and other unsupported images to documents', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['id' => 'WEBP'])
        ->push(['messages' => [['id' => 'wamid.sticker']]])
        ->push(['id' => 'GIF'])
        ->push(['messages' => [['id' => 'wamid.document']]])]);
    $threadId = new ThreadId('whatsapp', '15551234567');

    $this->driver->sendAttachments($threadId, '', [Attachment::fromContent('webp', 'sticker.webp', 'image/webp')]);
    $this->driver->sendAttachments($threadId, '', [Attachment::fromContent('gif', 'animation.gif', 'image/gif')]);

    Http::assertSent(fn ($request): bool => ($request['sticker']['id'] ?? null) === 'WEBP');
    Http::assertSent(fn ($request): bool => ($request['document']['id'] ?? null) === 'GIF');
});

it('reports that WhatsApp messages cannot be edited', function (): void {
    $threadId = new ThreadId('whatsapp', '15551234567');

    Converse::threadFor($threadId)->edit(new SentMessage($threadId, 'wamid.1'), 'Updated');
})->throws(RuntimeException::class, 'does not support editing');
