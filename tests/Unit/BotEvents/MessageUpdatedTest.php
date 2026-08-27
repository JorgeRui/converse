<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('derives its routing data from the updated message', function (): void {
    $message = new Message(
        new ThreadId('slack', 'C1', 'T1'),
        'Updated',
        new Author('U1'),
        new DateTimeImmutable,
        id: 'M1',
        eventId: 'E1',
    );
    $event = new MessageUpdated($message);

    expect($event->threadId)->toBe($message->threadId)
        ->and($event->author)->toBe($message->author)
        ->and($event->id)->toBe('E1');
});

it('serializes without its resolved thread', function (): void {
    $message = new Message(new ThreadId('slack', 'C1', 'T1'), 'Updated', new Author('U1'), new DateTimeImmutable, id: 'M1', eventId: 'E1');
    $event = new MessageUpdated($message);
    $event->withThread($message->thread());

    $restored = unserialize(serialize($event));

    expect($restored)->toBeInstanceOf(MessageUpdated::class)
        ->and($restored->message->text)->toBe('Updated');
});
