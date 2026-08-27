<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\ConverseTools;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetChannelInfo;
use Laravel\Converse\Ai\Tools\GetMessages;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListParticipants;
use Laravel\Converse\Ai\Tools\ReactToMessage;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\SubscribeToThread;
use Laravel\Converse\Ai\Tools\UnsubscribeFromThread;
use Laravel\Converse\Ai\Tools\UpdateAgentStatus;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplateMessage;

it('collects the read-only thread context tools', function (): void {
    expect(ConverseTools::threadContext()->map(fn (object $tool): string => $tool::class)->all())->toBe([
        GetMessages::class,
        ListParticipants::class,
        GetUser::class,
        GetChannelInfo::class,
    ]);
});

it('collects the messaging tools', function (): void {
    expect(ConverseTools::messaging()->map(fn (object $tool): string => $tool::class)->all())->toBe([
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        ReactToMessage::class,
        RemoveReaction::class,
        UpdateAgentStatus::class,
    ]);
});

it('collects every platform agnostic tool and runs them without approval', function (): void {
    $tools = ConverseTools::all();

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        GetMessages::class,
        ListParticipants::class,
        GetUser::class,
        GetChannelInfo::class,
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        ReactToMessage::class,
        RemoveReaction::class,
        UpdateAgentStatus::class,
        SubscribeToThread::class,
        UnsubscribeFromThread::class,
    ]);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }
});

it('may require approval on any write tool', function (): void {
    $tools = [
        new SendMessage()->requireApproval(),
        new DeleteMessage()->requireApproval(),
        new SubscribeToThread()->requireApproval(),
        new SendEphemeralMessage()->requireApproval(),
        new SendTemplateMessage(['order_update'])->requireApproval(),
    ];

    foreach ($tools as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('describes every tool and exposes its parameters', function (): void {
    $tools = [
        ...ConverseTools::all(),
        new SendEphemeralMessage,
        new SendTemplateMessage(['order_update']),
    ];

    $parameters = [];

    foreach ($tools as $tool) {
        expect($tool->description())->not->toBeEmpty();

        $parameters[class_basename($tool)] = array_keys($tool->schema(new JsonSchemaTypeFactory));
    }

    expect($parameters)->toBe([
        'GetMessages' => ['limit', 'before_message_id', 'scope'],
        'ListParticipants' => [],
        'GetUser' => [],
        'GetChannelInfo' => [],
        'SendMessage' => ['text'],
        'EditMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'ReactToMessage' => ['message_id', 'emoji'],
        'RemoveReaction' => ['message_id', 'emoji'],
        'UpdateAgentStatus' => ['status'],
        'SubscribeToThread' => [],
        'UnsubscribeFromThread' => [],
        'SendEphemeralMessage' => ['text'],
        'SendTemplateMessage' => ['name', 'language', 'parameters'],
    ]);
});
