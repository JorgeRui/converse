<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetSender;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('describes the sender driving the current turn with the application user it resolves to', function (): void {
    Converse::fake();
    Converse::resolveUsersUsing(fn (Author $author): ?Authenticatable => $author->id === 'U1'
        ? new GenericUser(['id' => 42])
        : null);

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
            'email' => 'jane@example.com',
            'is_bot' => false,
            'user' => ['id' => 42],
        ]);
    });
});

it('exposes the data an array resolver returns for the sender', function (): void {
    Converse::fake();
    Converse::resolveUsersUsing(fn (Author $author): ?array => $author->id === 'U1'
        ? ['id' => 42, 'plan' => 'pro']
        : null);

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new Author('U1', 'Jane'));

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetSender($context)->handle(new Request), true)['user'])
            ->toBe(['id' => 42, 'plan' => 'pro']);
    });
});

it('falls back to the platform profile when no application user resolves', function (): void {
    Converse::fake()->withUserInfo(new Author('U9', 'Sam Smith', 'samsmith', email: 'sam@example.com'));

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), new Author('U9'));

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetSender($context)->handle(new Request), true))->toBe([
            'id' => 'U9',
            'name' => 'Sam Smith',
            'username' => 'samsmith',
            'email' => 'sam@example.com',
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
        expect(new GetSender($context)->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});
