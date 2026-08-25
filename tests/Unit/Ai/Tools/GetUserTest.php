<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('looks up participants of the active thread only', function (): void {
    Converse::fake();
    Converse::resolveUsersUsing(fn (Author $author): ?Authenticatable => $author->id === 'user-1'
        ? new GenericUser(['id' => 42])
        : null);

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));
    $thread->send('Seeding the transcript');

    $context->for($thread, function () use ($context): void {
        expect(new GetUser($context)->handle(new Request(['user_id' => 'ghost'])))
            ->toBe('No participant with that ID has been seen in the active thread.');
    });
});
