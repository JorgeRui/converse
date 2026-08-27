<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('sends an ephemeral message to the active thread user', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), new User('user-1', 'Taylor'));

    $context->for($thread, function (): void {
        expect(new CreateEphemeralMessage()->handle(new Request(['text' => 'Only for you'])))
            ->toStartWith('Ephemeral message [');
    });
});

it('reports a thread with no recipient instead of throwing', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);

    $context->for(Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1')), function (): void {
        expect(new CreateEphemeralMessage()->handle(new Request(['text' => 'Only for you'])))
            ->toBe('The active thread has no known sender to receive an ephemeral message.');
    });
});
