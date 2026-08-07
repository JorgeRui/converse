<?php

declare(strict_types=1);

use Laravel\Converse\ConversationKey;

it('round-trips through encode and decode', function () {
    $key = new ConversationKey('slack', 'C123', '1700000000.000100');

    $decoded = ConversationKey::decode($key->encode());

    expect($decoded->driver)->toBe('slack')
        ->and($decoded->channel)->toBe('C123')
        ->and($decoded->thread)->toBe('1700000000.000100');
});

it('round-trips identifiers containing colons and unicode', function () {
    $key = new ConversationKey('telegram', 'team:general/чат', 'a:b:c');

    $decoded = ConversationKey::decode($key->encode());

    expect($decoded->channel)->toBe('team:general/чат')
        ->and($decoded->thread)->toBe('a:b:c');
});

it('encodes a missing thread as an empty segment', function () {
    $key = new ConversationKey('discord', 'CH1');

    expect($key->encode())->toBe('discord:'.rtrim(strtr(base64_encode('CH1'), '+/', '-_'), '=').':')
        ->and(ConversationKey::decode($key->encode())->thread)->toBeNull();
});

it('casts to its encoded string form', function () {
    $key = new ConversationKey('slack', 'C123');

    expect((string) $key)->toBe($key->encode());
});

it('rejects malformed keys', function () {
    ConversationKey::decode('not-a-key');
})->throws(InvalidArgumentException::class);
