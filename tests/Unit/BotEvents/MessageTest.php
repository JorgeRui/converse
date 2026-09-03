<?php

declare(strict_types=1);

use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('serializes message data without its resolved thread', function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');

    $message = new Message(
        thread: new Thread('telegram', '12345'),
        text: 'Latest',
        user: new User('1', isBot: true),
        sentAt: new DateTimeImmutable('@1700000000'),
        isDirectMessage: true,
        id: '12345:55',
        eventId: '100001',
        editedAt: new DateTimeImmutable('@1700000010'),
    );
    $thread = new Thread('telegram', '12345');
    $message = $message
        ->withOthers(collect([new Message($message->thread(), 'Earlier', new User('2'), new DateTimeImmutable)]))
        ->withThread($thread);

    $serialized = serialize($message);
    $restored = unserialize($serialized);

    expect($serialized)->not->toContain(TelegramDriver::class)
        ->and($restored)->toBeInstanceOf(Message::class)
        ->and($restored->id())->toBe('12345:55')
        ->and($restored->eventId())->toBe('100001')
        ->and($restored->sentAt()->getTimestamp())->toBe(1700000000)
        ->and($restored->editedAt()?->getTimestamp())->toBe(1700000010)
        ->and($restored->user()->isBot())->toBeTrue()
        ->and($restored->others()[0]->text())->toBe('Earlier')
        ->and($restored->thread())->not->toBe($thread);
});

it('assembles the turn it covers, driving message last', function (): void {
    $thread = new Thread('telegram', '12345');
    $message = new Message($thread, 'Newest', new User('1'), new DateTimeImmutable)->withOthers(collect([
        new Message($thread, 'First', new User('1'), new DateTimeImmutable),
        new Message($thread, 'Second', new User('1'), new DateTimeImmutable),
    ]));

    expect($message->batch()->map(fn (Message $message): string => $message->text())->all())->toBe(['First', 'Second', 'Newest'])
        ->and(new Message($thread, 'Only', new User('1'), new DateTimeImmutable)->batch()->map(fn (Message $message): string => $message->text())->all())->toBe(['Only']);
});

it('converts messages to Laravel arrays and JSON', function (): void {
    $message = new Message(
        thread: new Thread('telegram', '12345', '9'),
        text: 'Hello',
        user: new User('1', 'Jane', 'jane'),
        sentAt: new DateTimeImmutable('2026-08-09T10:20:30+00:00'),
        isMention: true,
        id: '12345:55',
        eventId: '100001',
    );

    $array = $message->toArray();
    $json = json_encode($message, JSON_THROW_ON_ERROR);

    expect($array['thread_id'])->toBe([
        'connection' => 'telegram',
        'channel' => '12345',
        'thread' => '9',
        'user' => null,
        'direct_message' => false,
        'bot' => null,
        'message_id' => null,
    ])->and($array['user']['is_self'])->toBeFalse()
        ->and($array['is_mention'])->toBeTrue()
        ->and($array['sent_at'])->toBe('2026-08-09T10:20:30+00:00')
        ->and($json)->toContain('"event_id":"100001"');
});

it('derives a new message instead of rewriting the one it was given', function (): void {
    $thread = new Thread('telegram', '12345');
    $message = new Message($thread, 'Newest', new User('1'), new DateTimeImmutable);

    $derived = $message
        ->withText('Rewritten')
        ->withThread(new Thread('telegram', '67890'))
        ->withStorageId(7)
        ->withOthers(collect([new Message($thread, 'Earlier', new User('1'), new DateTimeImmutable)]))
        ->withAttachments(collect(), collect([new Attachment(AttachmentType::Audio, name: 'voice.ogg', unavailable: 'unreadable')]));

    expect($message->text())->toBe('Newest')
        ->and($message->thread())->toBe($thread)
        ->and($message->storageId())->toBeNull()
        ->and($message->others())->toBeEmpty()
        ->and($message->unavailable())->toBeEmpty()
        ->and($derived)->not->toBe($message)
        ->and($derived->text())->toBe('Rewritten')
        ->and($derived->thread()->channel()->id())->toBe('67890')
        ->and($derived->storageId())->toBe(7)
        ->and($derived->others())->toHaveCount(1)
        ->and($derived->unavailable())->toHaveCount(1);
});
