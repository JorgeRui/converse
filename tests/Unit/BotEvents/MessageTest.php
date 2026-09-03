<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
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
        meta: ['raw' => ['message_id' => 55]],
        eventId: '100001',
        editedAt: new DateTimeImmutable('@1700000010'),
    );
    $message->withOthers([new Message($message->thread(), 'Earlier', new User('2'), new DateTimeImmutable)]);
    $thread = new Thread('telegram', '12345');
    $message->withThread($thread);

    $serialized = serialize($message);
    $restored = unserialize($serialized);

    expect($serialized)->not->toContain(TelegramDriver::class)
        ->and($restored)->toBeInstanceOf(Message::class)
        ->and($restored->id())->toBe('12345:55')
        ->and($restored->meta()['raw'])->toBe(['message_id' => 55])
        ->and($restored->eventId())->toBe('100001')
        ->and($restored->sentAt()->getTimestamp())->toBe(1700000000)
        ->and($restored->editedAt()?->getTimestamp())->toBe(1700000010)
        ->and($restored->user()->isBot())->toBeTrue()
        ->and($restored->others()[0]->text())->toBe('Earlier')
        ->and($restored->thread())->not->toBe($thread);
});

it('assembles the turn it covers, driving message last', function (): void {
    $thread = new Thread('telegram', '12345');
    $message = new Message($thread, 'Newest', new User('1'), new DateTimeImmutable);
    $message->withOthers([
        new Message($thread, 'First', new User('1'), new DateTimeImmutable),
        new Message($thread, 'Second', new User('1'), new DateTimeImmutable),
    ]);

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
        meta: ['raw' => ['message_id' => 55]],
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
        ->and($array['meta']['raw'])->toBe(['message_id' => 55])
        ->and($array['sent_at'])->toBe('2026-08-09T10:20:30+00:00')
        ->and($json)->toContain('"event_id":"100001"');
});
