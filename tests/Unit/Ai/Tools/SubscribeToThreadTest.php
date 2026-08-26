<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\SubscribeToThread;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('subscribes the active thread', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function () use ($context): void {
        expect(new SubscribeToThread($context)->handle(new Request))
            ->toBe('Subscribed to the active thread.');
    });

    expect($thread->isSubscribed())->toBeTrue();
});
