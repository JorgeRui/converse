<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\CreateReaction;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('adds a reaction to a message in the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new CreateReaction()->handle(new Request(['message_id' => 'message-1', 'emoji' => 'thumbsup'])))
            ->toBe('Reaction added.');
    });

    expect($fake->reactions[0]['message']->threadId)->toEqual($thread->threadId())
        ->and($fake->reactions[0]['message']->id)->toBe('message-1')
        ->and($fake->reactions[0]['emoji'])->toBe('👍');
});
