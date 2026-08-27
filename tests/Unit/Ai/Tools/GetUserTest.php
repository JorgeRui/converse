<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('describes the sender driving the current turn by default', function (): void {
    Converse::fake();

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(
        new ThreadId('fake', 'C1', 'T1'),
        new Author('U1', 'Jane', 'janedoe', email: 'jane@example.com'),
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
    Converse::fake()->withUserInfo(new Author('U9', 'Sam Smith', 'samsmith', email: 'sam@example.com'));

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new Author('U9'));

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

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'));

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});

it('describes another user by id', function (): void {
    Converse::fake()->withUserInfo(new Author('U7', 'Ada Lovelace', 'ada'));

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new Author('U1', 'Jane'));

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

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new Author('U1', 'Jane'));

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request(['user_id' => 'U404'])))
            ->toBe('No profile is available for user [U404] on the [fake] platform.');
    });
});
