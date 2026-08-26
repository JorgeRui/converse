<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('posts an additional message to the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function () use ($context): void {
        expect(new SendMessage($context)->handle(new Request(['text' => 'Still working on it'])))
            ->toBe('Message [fake-1] sent.');
    });

    expect($fake->sent[0]['content'])->toBe('Still working on it')
        ->and($fake->sent[0]['threadId'])->toEqual($thread->threadId);
});
