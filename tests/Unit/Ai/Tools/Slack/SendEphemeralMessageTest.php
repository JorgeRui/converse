<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('sends an ephemeral message to the active thread author', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), new Author('user-1', 'Taylor'));

    $context->for($thread, function () use ($context): void {
        expect(new SendEphemeralMessage($context)->handle(new Request(['text' => 'Only for you'])))
            ->toStartWith('Ephemeral message [');
    });
});

it('reports unsupported platform capabilities instead of throwing', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);

    $context->for(Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1')), function () use ($context): void {
        expect(new SendEphemeralMessage($context)->handle(new Request(['text' => 'Only for you'])))
            ->toBe('Unable to send an ephemeral message without a recipient.');
    });
});
