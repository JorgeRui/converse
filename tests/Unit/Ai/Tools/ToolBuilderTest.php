<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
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

it('describes every tool it can build and exposes its parameters', function (): void {
    $tools = iterator_to_array(Converse::tools()
        ->messages()->channelMessages()->participants()->user()->channel()->typing()
        ->send()->slackEphemeral()->whatsAppTemplate(['order_update'])
        ->react()->removeReaction()->edit()->delete()->subscribe()->unsubscribe());

    $parameters = [];

    foreach ($tools as $tool) {
        expect($tool->description())->not->toBeEmpty();

        $parameters[class_basename($tool)] = array_keys($tool->schema(new JsonSchemaTypeFactory));
    }

    expect($parameters)->toBe([
        'Messages' => ['limit', 'before_message_id'],
        'ChannelMessages' => ['limit', 'before_message_id'],
        'Participants' => [],
        'GetUser' => ['user_id'],
        'ChannelInfo' => [],
        'Typing' => ['status'],
        'SendMessage' => ['text'],
        'SendEphemeral' => ['text'],
        'SendTemplate' => ['name', 'language', 'parameters'],
        'React' => ['message_id', 'emoji'],
        'RemoveReaction' => ['message_id', 'emoji'],
        'EditMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'Subscribe' => [],
        'Unsubscribe' => [],
    ]);
});
