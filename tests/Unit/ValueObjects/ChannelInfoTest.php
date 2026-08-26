<?php

declare(strict_types=1);

use Laravel\Converse\ValueObjects\ChannelInfo;

it('serializes to an array and to JSON', function (): void {
    $info = new ChannelInfo('C123', 'general', false, 12, ['is_archived' => false]);

    expect($info->toArray())->toBe([
        'id' => 'C123',
        'name' => 'general',
        'is_direct_message' => false,
        'member_count' => 12,
        'raw' => ['is_archived' => false],
    ])
        ->and(json_decode(json_encode($info, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($info->toArray());
});
