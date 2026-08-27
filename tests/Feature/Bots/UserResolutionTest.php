<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('resolves users through the registered user resolver', function (): void {
    Converse::resolveUsersUsing(function (Author $author, string $connection): ?User {
        expect($connection)->toBe('telegram');

        return $author->username === 'janedoe' ? new User : null;
    });

    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1', username: 'janedoe'),
        sentAt: new DateTimeImmutable,
    );

    expect($message->user())->toBeInstanceOf(User::class);
});

it('returns null from user() when no user resolver is registered', function (): void {
    $message = new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: 'hi',
        author: new Author('U1'),
        sentAt: new DateTimeImmutable,
    );

    expect($message->user())->toBeNull();
});
