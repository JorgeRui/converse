<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ChannelInfo;
use Laravel\Converse\Ai\Tools\ChannelMessages;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\Messages;
use Laravel\Converse\Ai\Tools\Participants;
use Laravel\Converse\Ai\Tools\React;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeral;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Typing;
use Laravel\Converse\Ai\Tools\Unsubscribe;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplate;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

it('builds explicit current-thread tools that run without approval by default', function (): void {
    $tools = iterator_to_array(Converse::tools()->messages()->send()->react(requireApproval: true));

    expect($tools)->toHaveCount(3)
        ->and($tools[0])->toBeInstanceOf(Messages::class)
        ->and($tools[1])->toBeInstanceOf(SendMessage::class)
        ->and($tools[2])->toBeInstanceOf(React::class)
        ->and($tools[1])->toBeInstanceOf(Approvable::class)
        ->and($tools[1]->shouldRequestApproval(new Request))->toBeNull()
        ->and($tools[2]->shouldRequestApproval(new Request))->not->toBeNull();
});

it('builds current-channel and thread-management tools', function (): void {
    $tools = iterator_to_array(Converse::tools()
        ->channelMessages()
        ->participants()
        ->channel()
        ->removeReaction()
        ->edit()
        ->delete()
        ->subscribe()
        ->unsubscribe()
        ->typing());

    expect($tools)->toHaveCount(9)
        ->and(array_map(fn (object $tool): string => $tool::class, $tools))->toBe([
            ChannelMessages::class,
            Participants::class,
            ChannelInfo::class,
            RemoveReaction::class,
            EditMessage::class,
            DeleteMessage::class,
            Subscribe::class,
            Unsubscribe::class,
            Typing::class,
        ]);

    foreach ([3, 4, 5, 6, 7] as $index) {
        expect($tools[$index])->toBeInstanceOf(Approvable::class)
            ->and($tools[$index]->shouldRequestApproval(new Request))->toBeNull();
    }
});

it('may require approval on any write tool', function (): void {
    $tools = iterator_to_array(Converse::tools()
        ->subscribe(requireApproval: true)
        ->unsubscribe(requireApproval: true)
        ->slackEphemeral(requireApproval: true)
        ->whatsAppTemplate(requireApproval: true));

    foreach ($tools as $tool) {
        expect($tool)->toBeInstanceOf(Approvable::class)
            ->and($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('looks up participants of the active thread only', function (): void {
    Converse::fake();
    Converse::resolveUsersUsing(fn (Author $author): ?Authenticatable => $author->id === 'user-1'
        ? new GenericUser(['id' => 42])
        : null);

    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));
    $thread->send('Seeding the transcript');
    $context->enter($thread);

    try {
        $tool = new GetUser($context);

        expect($tool->handle(new Request(['user_id' => 'ghost'])))
            ->toBe('No participant with that ID has been seen in the active thread.');
    } finally {
        $context->leave();
    }
});

it('sends connection specific ephemerals and templates within the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $author = new Author('user-1', 'Taylor');
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'), $author);
    $context->enter($thread);

    try {
        expect((new SendEphemeral($context))->handle(new Request(['text' => 'Only for you'])))
            ->toStartWith('Ephemeral message [')
            ->and((new SendTemplate($context, ['order_update']))->handle(new Request([
                'name' => 'order_update',
                'language' => 'en_US',
                'parameters' => ['ABC-1', 'today'],
            ])))->toContain('Template [order_update] sent')
            ->and((new SendTemplate($context, ['order_update']))->handle(new Request([
                'name' => 'invented_template',
                'language' => 'en_US',
            ])))->toBe('That template is not allowed. Allowed templates: order_update.');
    } finally {
        $context->leave();
    }

    expect($fake->templates)->toHaveCount(1)
        ->and($fake->templates[0]['components'])->toBe([[
            'type' => 'body',
            'parameters' => [
                ['type' => 'text', 'text' => 'ABC-1'],
                ['type' => 'text', 'text' => 'today'],
            ],
        ]]);
});

it('reports unsupported platform capabilities instead of throwing', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $context->enter(Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1')));

    try {
        expect((new SendEphemeral($context))->handle(new Request(['text' => 'Only for you'])))
            ->toBe('Unable to send an ephemeral message without a recipient.');
    } finally {
        $context->leave();
    }
});

it('pages thread messages newest first with a cursor', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    foreach (range(1, 5) as $number) {
        $thread->send("Message {$number}");
    }

    $context->enter($thread);

    try {
        $tool = new Messages($context);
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
    } finally {
        $context->leave();
    }
});

it('fails closed outside an active Converse agent context', function (): void {
    $tool = new Messages(app(AgentContext::class));

    $tool->handle(new Request);
})->throws(RuntimeException::class, 'only be used while handling');

it('executes active-thread mutations without accepting a target scope', function (): void {
    $fake = Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));
    $context->enter($thread);

    try {
        expect((new RemoveReaction($context))->handle(new Request(['message_id' => 'message-1', 'emoji' => 'white_check_mark'])))
            ->toBe('Reaction removed.')
            ->and((new EditMessage($context))->handle(new Request(['message_id' => 'message-1', 'text' => 'Updated'])))
            ->toBe('Message [message-1] edited.')
            ->and((new DeleteMessage($context))->handle(new Request(['message_id' => 'message-1'])))
            ->toBe('Message deleted.')
            ->and((new Typing($context))->handle(new Request(['status' => 'Searching documentation'])))
            ->toBe('Typing indicator updated.')
            ->and((new Subscribe($context))->handle(new Request))
            ->toBe('Subscribed to the active thread.')
            ->and($thread->isSubscribed())->toBeTrue()
            ->and((new Unsubscribe($context))->handle(new Request))
            ->toBe('Unsubscribed from the active thread.')
            ->and($thread->isSubscribed())->toBeFalse();
    } finally {
        $context->leave();
    }

    expect($fake->removedReactions[0]['message']->threadId)->toEqual($thread->threadId)
        ->and($fake->edited[0]['message']->threadId)->toEqual($thread->threadId)
        ->and($fake->deleted[0]->threadId)->toEqual($thread->threadId)
        ->and($fake->typings[0]['threadId'])->toEqual($thread->threadId)
        ->and($fake->typings[0]['status'])->toBe('Searching documentation');
});
