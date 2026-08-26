<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\UnsubscribeFromThread;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('unsubscribes the active thread', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));
    $thread->subscribe();

    $context->for($thread, function () use ($context): void {
        expect(new UnsubscribeFromThread($context)->handle(new Request))
            ->toBe('Unsubscribed from the active thread.');
    });

    expect($thread->isSubscribed())->toBeFalse();
});
