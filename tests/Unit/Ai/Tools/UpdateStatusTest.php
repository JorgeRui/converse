<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('updates the typing status of the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new UpdateStatus()->handle(new Request(['status' => 'Searching documentation'])))
            ->toBe('Typing indicator updated.');
    });

    expect($fake->typings[0]['threadId'])->toEqual($thread->threadId())
        ->and($fake->typings[0]['status'])->toBe('Searching documentation');
});
