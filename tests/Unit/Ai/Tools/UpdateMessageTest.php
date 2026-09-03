<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\UpdateMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('edits a message in the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));
    $sent = $thread->send('Hello');

    $context->for($thread, function () use ($sent): void {
        expect(new UpdateMessage()->handle(new Request(['message_id' => $sent->id, 'text' => 'Updated'])))
            ->toBe("Message [{$sent->id}] edited.");
    });

    expect($fake->edited[0]['message']->threadId)->toEqual($thread->threadId());
});

it('refuses to edit a message this bot did not post', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new UpdateMessage()->handle(new Request(['message_id' => 'message-1', 'text' => 'Updated'])))
            ->toBe('That message was not posted by this bot, so it cannot be edited.');
    });

    expect($fake->edited)->toBeEmpty();
});
