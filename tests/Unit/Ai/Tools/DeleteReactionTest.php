<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('removes a reaction from the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new DeleteReaction()->handle(new Request(['message_id' => 'message-1', 'emoji' => 'white_check_mark'])))
            ->toBe('Reaction removed.');
    });

    expect($fake->removedReactions[0]['message']->threadId)->toEqual($thread->threadId());
});
