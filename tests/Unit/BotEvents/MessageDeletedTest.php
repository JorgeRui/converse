<?php

declare(strict_types=1);
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('serializes without its resolved thread', function (): void {
    $thread = new Thread('slack', 'C1', 'T1');
    $event = new MessageDeleted($thread, 'M1', new User('U1'), eventId: 'E2');
    $event = $event->withThread($thread);

    $restored = unserialize(serialize($event));

    expect($restored)->toBeInstanceOf(MessageDeleted::class)
        ->and($restored->messageId())->toBe('M1');
});
