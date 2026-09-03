<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('subscribes the active thread', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function (): void {
        expect(new CreateSubscription()->handle(new Request))
            ->toBe('Subscribed to the active thread.');
    });

    expect($thread->isSubscribed())->toBeTrue();
});
