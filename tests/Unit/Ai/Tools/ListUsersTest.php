<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('lists the non-bot users of the active thread and completes nameless profiles from the platform', function (): void {
    Converse::fake()->withUserInfo(new User('U3', 'Sam Smith', 'samsmith'));
    Converse::bot('demo')->connection('fake');
    $threadId = new ThreadId('fake', 'C1', 'T1');
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($threadId, 'Hi', new User('U1', 'Jane', 'janedoe'), new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message($threadId, 'Hey', new User('U2', 'Taylor'), new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message($threadId, 'Hello', new User('U3'), new DateTimeImmutable, isDirectMessage: true, id: '3'));
    $thread->send('Welcome');

    $context = app(AgentContext::class);
    $context->for($thread, function (): void {
        expect(json_decode(new ListUsers()->handle(new Request), true))->toBe([
            ['id' => 'U3', 'name' => 'Sam Smith', 'username' => 'samsmith', 'is_bot' => false],
            ['id' => 'U2', 'name' => 'Taylor', 'username' => null, 'is_bot' => false],
            ['id' => 'U1', 'name' => 'Jane', 'username' => 'janedoe', 'is_bot' => false],
        ]);
    });
});

it('caps the listed users at the most recent speakers', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');
    $threadId = new ThreadId('fake', 'C1', 'T1');
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    foreach (range(1, 30) as $index) {
        Converse::incoming('demo', new Message($threadId, "Hi {$index}", new User("U{$index}"), new DateTimeImmutable, isDirectMessage: true, id: (string) $index));
    }

    app(AgentContext::class)->for($thread, function (): void {
        $ids = array_column((array) json_decode(new ListUsers()->handle(new Request), true), 'id');

        expect($ids)->toHaveCount(25)
            ->and($ids[0])->toBe('U30')
            ->and($ids[24])->toBe('U6');
    });
});
