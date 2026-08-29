<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('describes the sender driving the current turn by default', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(
        new ThreadId('fake', 'C1', 'T1'),
        new User('U1', 'Jane', 'janedoe'),
    );

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request), true))->toBe([
            'id' => 'U1',
            'name' => 'Jane',
            'username' => 'janedoe',
            'is_bot' => false,
        ]);
    });
});

it('completes the sender from the platform profile', function (): void {
    Converse::fake()->withUserInfo(new User('U9', 'Sam Smith', 'samsmith'));

    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new User('U9'));

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request), true))->toBe([
            'id' => 'U9',
            'name' => 'Sam Smith',
            'username' => 'samsmith',
            'is_bot' => false,
        ]);
    });
});

it('reports when the active thread has no known sender', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'));

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});

it('describes another user by id', function (): void {
    Converse::fake()->withUserInfo(new User('U7', 'Ada Lovelace', 'ada'));

    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new User('U1', 'Jane'));

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request(['user_id' => 'U7'])), true))->toBe([
            'id' => 'U7',
            'name' => 'Ada Lovelace',
            'username' => 'ada',
            'is_bot' => false,
        ]);
    });
});

it('reports when a user id has no profile on the active platform', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new User('U1', 'Jane'));

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request(['user_id' => 'U404'])))
            ->toBe('No profile is available for user [U404] on the [fake] platform.');
    });
});
