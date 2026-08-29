<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('subscribes the active thread', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new CreateSubscription()->handle(new Request))
            ->toBe('Subscribed to the active thread.');
    });

    expect($thread->isSubscribed())->toBeTrue();
});
