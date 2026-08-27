<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetMessages;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('pages thread messages newest first with a cursor', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    foreach (range(1, 5) as $number) {
        $thread->send("Message {$number}");
    }

    $context->for($thread, function () use ($context): void {
        $tool = new GetMessages($context);
        $first = json_decode($tool->handle(new Request(['limit' => 2])), true);

        expect($first['messages'])->toHaveCount(2)
            ->and(array_column($first['messages'], 'text'))->toBe(['Message 5', 'Message 4'])
            ->and($first['next_before_message_id'])->toBe($first['messages'][1]['id']);

        $second = json_decode($tool->handle(new Request([
            'limit' => 2,
            'before_message_id' => $first['next_before_message_id'],
        ])), true);

        expect(array_column($second['messages'], 'text'))->toBe(['Message 3', 'Message 2']);

        $last = json_decode($tool->handle(new Request([
            'before_message_id' => $second['next_before_message_id'],
        ])), true);

        expect(array_column($last['messages'], 'text'))->toBe(['Message 1'])
            ->and($last['next_before_message_id'])->toBeNull()
            ->and($tool->handle(new Request(['before_message_id' => 'nope'])))
            ->toStartWith('No message with that before_message_id');
    });
});

it('pages the active channel transcript newest first', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel one', new Author('U1'), new DateTimeImmutable, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel two', new Author('U1'), new DateTimeImmutable, id: '2'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel three', new Author('U1'), new DateTimeImmutable, id: '3'));

    $context = app(AgentContext::class);
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $context->for($thread, function () use ($context): void {
        $tool = new GetMessages($context);
        $first = json_decode($tool->handle(new Request(['limit' => 2, 'scope' => 'channel'])), true);

        expect(array_column($first['messages'], 'text'))->toBe(['Channel three', 'Channel two'])
            ->and($first['next_before_message_id'])->toBe($first['messages'][1]['id']);

        $second = json_decode($tool->handle(new Request([
            'scope' => 'channel',
            'before_message_id' => $first['next_before_message_id'],
        ])), true);

        expect(array_column($second['messages'], 'text'))->toBe(['Channel one'])
            ->and($second['next_before_message_id'])->toBeNull();
    });
});
