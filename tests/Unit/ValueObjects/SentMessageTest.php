<?php

declare(strict_types=1);

use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

it('serializes to an array and to JSON', function (): void {
    $thread = new Thread('slack', 'C123', '1700000000.000100');
    $sent = new SentMessage($thread, '1700000000.000500', ['ok' => true]);

    expect($sent->toArray())->toBe([
        'thread_id' => $thread->toArray(),
        'id' => '1700000000.000500',
        'raw' => ['ok' => true],
    ])
        ->and(json_decode(json_encode($sent, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($sent->toArray());
});
