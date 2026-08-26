<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetChannelInfo;
use Laravel\Converse\Ai\Tools\GetChannelMessages;
use Laravel\Converse\Ai\Tools\GetThreadMessages;
use Laravel\Converse\Ai\Tools\ListParticipants;
use Laravel\Converse\Ai\Tools\ReactToMessage;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\SubscribeToThread;
use Laravel\Converse\Ai\Tools\UnsubscribeFromThread;
use Laravel\Converse\Ai\Tools\UpdateAgentStatus;
use Laravel\Converse\Facades\Converse;

it('builds explicit current-thread tools that run without approval by default', function (): void {
    $tools = iterator_to_array(Converse::tools()->messages()->send()->react(requireApproval: true));

    expect($tools)->toHaveCount(3)
        ->and($tools[0])->toBeInstanceOf(GetThreadMessages::class)
        ->and($tools[1])->toBeInstanceOf(SendMessage::class)
        ->and($tools[2])->toBeInstanceOf(ReactToMessage::class)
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
            GetChannelMessages::class,
            ListParticipants::class,
            GetChannelInfo::class,
            RemoveReaction::class,
            EditMessage::class,
            DeleteMessage::class,
            SubscribeToThread::class,
            UnsubscribeFromThread::class,
            UpdateAgentStatus::class,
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
        'GetThreadMessages' => ['limit', 'before_message_id'],
        'GetChannelMessages' => ['limit', 'before_message_id'],
        'ListParticipants' => [],
        'GetUser' => ['user_id'],
        'GetChannelInfo' => [],
        'UpdateAgentStatus' => ['status'],
        'SendMessage' => ['text'],
        'SendEphemeralMessage' => ['text'],
        'SendTemplateMessage' => ['name', 'language', 'parameters'],
        'ReactToMessage' => ['message_id', 'emoji'],
        'RemoveReaction' => ['message_id', 'emoji'],
        'EditMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'SubscribeToThread' => [],
        'UnsubscribeFromThread' => [],
    ]);
});
