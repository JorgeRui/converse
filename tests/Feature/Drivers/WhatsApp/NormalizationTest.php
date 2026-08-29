<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.webhook_secret', 'webhook-secret');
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

it('normalizes direct messages and matches contacts by WhatsApp ID', function (): void {
    $payload = payload('whatsapp/message');
    array_unshift($payload['entry'][0]['changes'][0]['value']['contacts'], [
        'profile' => ['name' => 'Wrong Contact'],
        'wa_id' => '15559999999',
    ]);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('Hello there')
        ->and($event->user->id)->toBe('15551234567')
        ->and($event->user->name)->toBe('Jane Doe')
        ->and($event->threadId->channel)->toBe('15551234567')
        ->and($event->isDirectMessage)->toBeTrue()
        ->and($event->id)->toBe('wamid.message-1')
        ->and($event->sentAt->getTimestamp())->toBe(1700000000);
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

it('normalizes media captions into message text', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.image-1',
        'timestamp' => '1700000001',
        'type' => 'image',
        'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'Receipt'],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBe('Receipt');
});

it('normalizes voice notes into an audio attachment', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.voice-1',
        'timestamp' => '1700000001',
        'type' => 'audio',
        'audio' => ['id' => 'VOICE1', 'mime_type' => 'audio/ogg', 'voice' => true],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBeEmpty()
        ->and($event->attachments)->toHaveCount(1)
        ->and($event->attachments[0]->type)->toBe(AttachmentType::Audio)
        ->and($event->attachments[0]->id)->toBe('VOICE1')
        ->and($event->attachments[0]->mimeType)->toBe('audio/ogg');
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

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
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
