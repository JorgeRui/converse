<?php

declare(strict_types=1);

use Laravel\Converse\ThreadId;

it('round-trips through encode and decode', function (): void {
    $threadId = new ThreadId('slack', 'C123', '1700000000.000100');

    $decoded = ThreadId::decode($threadId->encode());

    expect($decoded->connection)->toBe('slack')
        ->and($decoded->channel)->toBe('C123')
        ->and($decoded->thread)->toBe('1700000000.000100');
});

it('round-trips identifiers containing colons and unicode', function (): void {
    $threadId = new ThreadId('telegram', 'team:general/чат', 'a:b:c');

    $decoded = ThreadId::decode($threadId->encode());

    expect($decoded->channel)->toBe('team:general/чат')
        ->and($decoded->thread)->toBe('a:b:c');
});

it('encodes a missing thread as an empty segment', function (): void {
    $threadId = new ThreadId('discord', 'CH1');

    expect($threadId->encode())->toBe('discord:'.rtrim(strtr(base64_encode('CH1'), '+/', '-_'), '=').':')
        ->and(ThreadId::decode($threadId->encode())->thread)->toBeNull();
});

it('casts to its encoded string form', function (): void {
    $threadId = new ThreadId('slack', 'C123');

    expect((string) $threadId)->toBe($threadId->encode());
});

it('rejects malformed keys', function (): void {
    ThreadId::decode('not-a-key');
})->throws(InvalidArgumentException::class);
