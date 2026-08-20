<?php

declare(strict_types=1);

use Laravel\Converse\ValueObjects\ChannelId;

it('is readonly', function (): void {
    expect(new ReflectionClass(ChannelId::class))->isReadOnly()->toBeTrue();
});

it('round-trips through encode and decode', function (): void {
    $channelId = new ChannelId('slack', 'team:general/чат');
    $decoded = ChannelId::decode($channelId->encode());

    expect($decoded)->toEqual($channelId)
        ->and((string) $channelId)->toBe($channelId->encode())
        ->and($channelId->toArray())->toBe([
            'connection' => 'slack',
            'channel' => 'team:general/чат',
        ])
        ->and(json_decode(json_encode($channelId, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($channelId->toArray());
});

it('rejects malformed channel keys', function (): void {
    ChannelId::decode('not-a-key');
})->throws(InvalidArgumentException::class);
