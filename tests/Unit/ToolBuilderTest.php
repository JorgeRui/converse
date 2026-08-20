<?php

declare(strict_types=1);

use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\ChannelInfo;
use Laravel\Converse\Ai\Tools\ChannelMessages;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\Messages;
use Laravel\Converse\Ai\Tools\Participants;
use Laravel\Converse\Ai\Tools\React;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Typing;
use Laravel\Converse\Ai\Tools\Unsubscribe;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('builds explicit current-thread tools with safe approval defaults', function (): void {
    $tools = iterator_to_array(Converse::tools()->messages()->send()->react(requireApproval: false));

    expect($tools)->toHaveCount(3)
        ->and($tools[0])->toBeInstanceOf(Messages::class)
        ->and($tools[1])->toBeInstanceOf(SendMessage::class)
        ->and($tools[2])->toBeInstanceOf(React::class)
        ->and($tools[1])->toBeInstanceOf(Approvable::class)
        ->and($tools[1]->shouldRequestApproval(new Request))->not->toBeNull()
        ->and($tools[2]->shouldRequestApproval(new Request))->toBeNull();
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

    foreach ([3, 4, 5, 6] as $index) {
        expect($tools[$index])->toBeInstanceOf(Approvable::class)
            ->and($tools[$index]->shouldRequestApproval(new Request))->not->toBeNull();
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
