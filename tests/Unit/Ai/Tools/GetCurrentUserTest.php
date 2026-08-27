<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetCurrentUser;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('returns the sender profile with the application data it resolves to', function (): void {
    Converse::fake();
    Converse::resolveUsersUsing(fn (Author $author): ?array => $author->id === 'U1'
        ? ['id' => 42, 'plan' => 'pro', 'open_tickets' => ['Broken export']]
        : null);

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(
        new ThreadId('fake', 'C1', 'T1'),
        new Author('U1', 'Jane', 'janedoe', email: 'jane@example.com'),
    );

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetCurrentUser($context)->handle(new Request), true))->toBe([
            'id' => 'U1',
            'name' => 'Jane',
            'username' => 'janedoe',
            'email' => 'jane@example.com',
            'is_bot' => false,
            'user' => ['id' => 42, 'plan' => 'pro', 'open_tickets' => ['Broken export']],
        ]);
    });
});

it('falls back to the platform profile when no application user resolves', function (): void {
    Converse::fake();

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(
        new ThreadId('fake', 'C1', 'T1'),
        new Author('U9', 'Sam', 'samsmith'),
    );

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetCurrentUser($context)->handle(new Request), true))->toBe([
            'id' => 'U9',
            'name' => 'Sam',
            'username' => 'samsmith',
            'email' => null,
            'is_bot' => false,
            'user' => null,
        ]);
    });
});

it('reports when the active thread has no known sender', function (): void {
    Converse::fake();

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'));

    $context->for($thread, function () use ($context): void {
        expect(new GetCurrentUser($context)->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});
