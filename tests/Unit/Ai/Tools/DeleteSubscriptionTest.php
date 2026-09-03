<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\DeleteSubscription;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('unsubscribes the active thread', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');
    $thread->subscribe();

    $context->for($thread, function (): void {
        expect(new DeleteSubscription()->handle(new Request))
            ->toBe('Unsubscribed from the active thread.');
    });

    expect($thread->isSubscribed())->toBeFalse();
});
