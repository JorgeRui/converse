<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ListParticipants;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('lists the non-bot participants of the active thread', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');
    $threadId = new ThreadId('fake', 'C1', 'T1');
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($threadId, 'Hi', new Author('U1', 'Jane', 'janedoe'), new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message($threadId, 'Hey', new Author('U2', 'Taylor'), new DateTimeImmutable, isDirectMessage: true, id: '2'));
    $thread->send('Welcome');

    $context = app(AgentContext::class);
    $context->for($thread, function () use ($context): void {
        expect(json_decode(new ListParticipants($context)->handle(new Request), true))->toBe([
            ['id' => 'U1', 'name' => 'Jane', 'username' => 'janedoe', 'is_bot' => false],
            ['id' => 'U2', 'name' => 'Taylor', 'username' => null, 'is_bot' => false],
        ]);
    });
});
