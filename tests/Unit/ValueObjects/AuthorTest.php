<?php

declare(strict_types=1);

use Laravel\Converse\ValueObjects\Author;

it('serializes to an array and to JSON', function (): void {
    $author = new Author('U1', 'Taylor', 'taylor', raw: ['tz' => 'UTC'], email: 'taylor@laravel.com');

    expect($author->toArray())->toBe([
        'id' => 'U1',
        'name' => 'Taylor',
        'username' => 'taylor',
        'email' => 'taylor@laravel.com',
        'is_bot' => false,
        'is_current_bot' => false,
        'raw' => ['tz' => 'UTC'],
    ])
        ->and(json_decode(json_encode($author, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($author->toArray());
});
