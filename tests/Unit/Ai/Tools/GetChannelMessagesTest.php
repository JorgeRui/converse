<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetChannelMessages;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('pages the active channel transcript newest first', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel one', new Author('U1'), id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel two', new Author('U1'), id: '2'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Channel three', new Author('U1'), id: '3'));

    $context = app(AgentContext::class);
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $context->for($thread, function () use ($context): void {
        $tool = new GetChannelMessages($context);
        $first = json_decode($tool->handle(new Request(['limit' => 2])), true);

        expect(array_column($first['messages'], 'text'))->toBe(['Channel three', 'Channel two'])
            ->and($first['next_before_message_id'])->toBe($first['messages'][1]['id']);

        $second = json_decode($tool->handle(new Request([
            'before_message_id' => $first['next_before_message_id'],
        ])), true);

        expect(array_column($second['messages'], 'text'))->toBe(['Channel one'])
            ->and($second['next_before_message_id'])->toBeNull();
    });
});
