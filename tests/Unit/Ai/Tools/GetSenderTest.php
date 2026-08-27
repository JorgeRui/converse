<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetSender;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('describes the sender driving the current turn', function (): void {
    Converse::fake();

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(
        new ThreadId('fake', 'C1', 'T1'),
        new Author('U1', 'Jane', 'janedoe', email: 'jane@example.com'),
    );

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetSender($context)->handle(new Request), true))->toBe([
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

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetSender($context)->handle(new Request), true))->toBe([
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

    $context->for($thread, function () use ($context): void {
        expect(new GetSender($context)->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});
