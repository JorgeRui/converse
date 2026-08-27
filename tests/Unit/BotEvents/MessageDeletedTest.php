<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('serializes without its resolved thread', function (): void {
    $threadId = new ThreadId('slack', 'C1', 'T1');
    $event = new MessageDeleted($threadId, 'M1', new User('U1'), id: 'E2');
    $event->withThread(new Message($threadId, 'Deleted', new User('U1'), new DateTimeImmutable)->thread());

    $restored = unserialize(serialize($event));

    expect($restored)->toBeInstanceOf(MessageDeleted::class)
        ->and($restored->messageId)->toBe('M1');
});
