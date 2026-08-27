<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\AddReaction;
use Laravel\Converse\Ai\Tools\Converse;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetMessages;
use Laravel\Converse\Ai\Tools\GetSender;
use Laravel\Converse\Ai\Tools\ListParticipants;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Ai\Tools\SubscribeThread;
use Laravel\Converse\Ai\Tools\UnsubscribeThread;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Ai\Tools\WhatsApp\SendTemplateMessage;

it('collects the read-only thread context tools', function (): void {
    expect(Converse::threadContext()->map(fn (object $tool): string => $tool::class)->all())->toBe([
        GetMessages::class,
        ListParticipants::class,
        GetSender::class,
        GetChannel::class,
    ]);
});

it('collects the messaging tools', function (): void {
    expect(Converse::messaging()->map(fn (object $tool): string => $tool::class)->all())->toBe([
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        AddReaction::class,
        RemoveReaction::class,
        UpdateStatus::class,
    ]);
});

it('collects every platform agnostic tool and runs them without approval', function (): void {
    $tools = Converse::all();

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        GetMessages::class,
        ListParticipants::class,
        GetSender::class,
        GetChannel::class,
        SendMessage::class,
        EditMessage::class,
        DeleteMessage::class,
        AddReaction::class,
        RemoveReaction::class,
        UpdateStatus::class,
        SubscribeThread::class,
        UnsubscribeThread::class,
    ]);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }
});

it('may require approval on any write tool', function (): void {
    $tools = [
        new SendMessage()->requireApproval(),
        new DeleteMessage()->requireApproval(),
        new SubscribeThread()->requireApproval(),
        new SendEphemeralMessage()->requireApproval(),
        new SendTemplateMessage(['order_update'])->requireApproval(),
    ];

    foreach ($tools as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('describes every tool and exposes its parameters', function (): void {
    $tools = [
        ...Converse::all(),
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
        'GetSender' => [],
        'GetChannel' => [],
        'SendMessage' => ['text'],
        'EditMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'AddReaction' => ['message_id', 'emoji'],
        'RemoveReaction' => ['message_id', 'emoji'],
        'UpdateStatus' => ['status'],
        'SubscribeThread' => [],
        'UnsubscribeThread' => [],
        'SendEphemeralMessage' => ['text'],
        'SendTemplateMessage' => ['name', 'language', 'parameters'],
    ]);
});
