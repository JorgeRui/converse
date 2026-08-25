<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('deletes a message in the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function () use ($context): void {
        expect(new DeleteMessage($context)->handle(new Request(['message_id' => 'message-1'])))
            ->toBe('Message deleted.');
    });

    expect($fake->deleted[0]->threadId)->toEqual($thread->threadId);
});
