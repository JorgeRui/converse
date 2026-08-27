<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\BotEvents\Message;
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

it('returns the participant profile with the application user it resolves to', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');
    Converse::resolveUsersUsing(fn (Author $author): ?Authenticatable => $author->id === 'U1'
        ? new GenericUser(['id' => 42])
        : null);
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message(
        new ThreadId('fake', 'C1', 'T1'),
        'Hi',
        new Author('U1', 'Jane', 'janedoe', email: 'jane@example.com'),
        new DateTimeImmutable,
        isDirectMessage: true,
        id: '1',
    ));

    $context = app(AgentContext::class);
    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetUser($context)->handle(new Request(['user_id' => 'U1'])), true))->toBe([
            'id' => 'U1',
            'name' => 'Jane',
            'username' => 'janedoe',
            'email' => 'jane@example.com',
            'is_bot' => false,
            'application_user_id' => 42,
        ]);
    });
});
