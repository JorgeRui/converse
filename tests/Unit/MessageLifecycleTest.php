<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('derives message update routing data from the updated message', function (): void {
    $message = new Message(
        new ThreadId('slack', 'C1', 'T1'),
        'Updated',
        new Author('U1'),
        id: 'M1',
        eventId: 'E1',
    );
    $event = new MessageUpdated($message);

    expect($event->threadId)->toBe($message->threadId)
        ->and($event->author)->toBe($message->author)
        ->and($event->id)->toBe('E1');
});

it('serializes lifecycle events without their resolved thread', function (): void {
    $threadId = new ThreadId('slack', 'C1', 'T1');
    $message = new Message($threadId, 'Updated', new Author('U1'), id: 'M1', eventId: 'E1');
    $updated = new MessageUpdated($message);
    $deleted = new MessageDeleted($threadId, 'M1', new Author('U1'), id: 'E2');
    $updated->withThread($message->thread());
    $deleted->withThread($message->thread());

    $restoredUpdate = unserialize(serialize($updated));
    $restoredDelete = unserialize(serialize($deleted));

    expect($restoredUpdate)->toBeInstanceOf(MessageUpdated::class)
        ->and($restoredUpdate->message->text)->toBe('Updated')
        ->and($restoredDelete)->toBeInstanceOf(MessageDeleted::class)
        ->and($restoredDelete->messageId)->toBe('M1');
});
