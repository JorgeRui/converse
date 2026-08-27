<?php

declare(strict_types=1);

use Laravel\Converse\ValueObjects\User;

it('serializes to an array and to JSON', function (): void {
    $user = new User('U1', 'Taylor', 'taylor', raw: ['tz' => 'UTC'], email: 'taylor@laravel.com');

    expect($user->toArray())->toBe([
        'id' => 'U1',
        'name' => 'Taylor',
        'username' => 'taylor',
        'email' => 'taylor@laravel.com',
        'is_bot' => false,
        'is_current_bot' => false,
        'raw' => ['tz' => 'UTC'],
    ])
        ->and(json_decode(json_encode($user, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($user->toArray());
});
