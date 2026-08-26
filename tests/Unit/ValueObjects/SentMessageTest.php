<?php

declare(strict_types=1);

use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

it('serializes to an array and to JSON', function (): void {
    $threadId = new ThreadId('slack', 'C123', '1700000000.000100');
    $sent = new SentMessage($threadId, '1700000000.000500', ['ok' => true]);

    expect($sent->toArray())->toBe([
        'thread_id' => $threadId->toArray(),
        'id' => '1700000000.000500',
        'raw' => ['ok' => true],
    ])
        ->and(json_decode(json_encode($sent, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($sent->toArray());
});
