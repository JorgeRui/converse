<?php

declare(strict_types=1);

use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadId;

it('serializes message data without its resolved thread', function (): void {
    config()->set('converse.connections.telegram.token', 'test-token');

    $message = new Message(
        threadId: new ThreadId('telegram', '12345'),
        text: 'Latest',
        author: new Author('1', isBot: true),
        isDirectMessage: true,
        id: '12345:55',
        meta: ['raw' => ['message_id' => 55]],
        eventId: '100001',
        sentAt: new DateTimeImmutable('@1700000000'),
        editedAt: new DateTimeImmutable('@1700000010'),
    );
    $message->withSkipped([new Message($message->threadId, 'Earlier', new Author('2'))]);
    $thread = Converse::threadFor(new ThreadId('telegram', '12345'));
    $message->withThread($thread);

    $serialized = serialize($message);
    $restored = unserialize($serialized);

    expect($serialized)->not->toContain(TelegramDriver::class)
        ->and($restored)->toBeInstanceOf(Message::class)
        ->and($restored->id)->toBe('12345:55')
        ->and($restored->meta['raw'])->toBe(['message_id' => 55])
        ->and($restored->eventId)->toBe('100001')
        ->and($restored->sentAt?->getTimestamp())->toBe(1700000000)
        ->and($restored->editedAt?->getTimestamp())->toBe(1700000010)
        ->and($restored->author->isBot)->toBeTrue()
        ->and($restored->skipped[0]->text)->toBe('Earlier')
        ->and($restored->thread())->not->toBe($thread);
});

it('restores messages cached before delivery metadata was added', function (): void {
    $message = new ReflectionClass(Message::class)->newInstanceWithoutConstructor();
    $message->__unserialize([
        'threadId' => new ThreadId('telegram', '12345'),
        'text' => 'Hello',
        'author' => new Author('1'),
        'isMention' => false,
        'isDirectMessage' => true,
        'id' => '12345:55',
        'meta' => [],
        'attachments' => [],
    ]);

    expect($message->eventId)->toBeNull()
        ->and($message->sentAt)->toBeNull()
        ->and($message->editedAt)->toBeNull()
        ->and($message->skipped)->toBeEmpty();
});

it('converts messages to Laravel arrays and JSON', function (): void {
    $message = new Message(
        threadId: new ThreadId('telegram', '12345', '9'),
        text: 'Hello',
        author: new Author('1', 'Jane', 'jane', email: 'jane@example.com'),
        isMention: true,
        id: '12345:55',
        meta: ['raw' => ['message_id' => 55]],
        attachments: [Attachment::fromContent('private bytes', 'report.pdf', 'application/pdf')],
        eventId: '100001',
        sentAt: new DateTimeImmutable('2026-08-09T10:20:30+00:00'),
    );

    $array = $message->toArray();
    $json = json_encode($message, JSON_THROW_ON_ERROR);

    expect($array['thread_id'])->toBe([
        'connection' => 'telegram',
        'channel' => '12345',
        'thread' => '9',
    ])->and($array['author']['email'])->toBe('jane@example.com')
        ->and($array['author']['is_current_bot'])->toBeFalse()
        ->and($array['is_mention'])->toBeTrue()
        ->and($array['meta']['raw'])->toBe(['message_id' => 55])
        ->and($array['sent_at'])->toBe('2026-08-09T10:20:30+00:00')
        ->and($array['attachments'][0])->toBe([
            'type' => 'file',
            'name' => 'report.pdf',
            'mime_type' => 'application/pdf',
            'size' => 13,
            'width' => null,
            'height' => null,
        ])->and($json)->toContain('"event_id":"100001"')
        ->and($json)->not->toContain('private bytes');
});
