<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\CreateMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ThreadId;

it('posts an additional message to the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function (): void {
        expect(new CreateMessage()->handle(new Request(['text' => 'Still working on it'])))
            ->toBe('Message [fake-1] sent.');
    });

    expect((string) $fake->sent[0]['content'])->toBe('Still working on it')
        ->and($fake->sent[0]['threadId'])->toEqual($thread->threadId());
});

it('rejects a missing text argument', function (): void {
    new CreateMessage()->handle(new Request([]));
})->throws(ValidationException::class, 'The text field is required.');
