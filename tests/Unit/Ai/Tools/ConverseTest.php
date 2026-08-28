<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Converse;
use Laravel\Converse\Ai\Tools\CreateMessage;
use Laravel\Converse\Ai\Tools\CreateReaction;
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Ai\Tools\DeleteSubscription;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\Ai\Tools\UpdateMessage;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Ai\Tools\WhatsApp\CreateTemplateMessage;
use Laravel\Converse\Facades\Converse as ConverseFacade;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    ConverseFacade::fake();

    $context = app(AgentContext::class);
    $thread = ConverseFacade::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $this->withinConverse = fn (Closure $callback): mixed => $context->for($thread, $callback);
});

it('registers no tools outside a converse agent run', function (): void {
    expect(Converse::threadContext())->toBeEmpty()
        ->and(Converse::messaging())->toBeEmpty()
        ->and(Converse::all())->toBeEmpty();
});

it('keeps the outer context active after a nested run', function (): void {
    $context = app(AgentContext::class);
    $thread = ConverseFacade::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function () use ($context, $thread): void {
        $context->for($thread, fn (): true => true);

        expect(Converse::threadContext())->not->toBeEmpty();
    });

    expect(Converse::threadContext())->toBeEmpty();
});

it('collects the read-only thread context tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::threadContext());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
    ]);
});

it('collects the messaging tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::messaging());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateMessage::class,
        UpdateMessage::class,
        DeleteMessage::class,
        CreateReaction::class,
        DeleteReaction::class,
        UpdateStatus::class,
    ]);
});

it('collects every platform agnostic tool and runs them without approval', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::all());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        CreateMessage::class,
        UpdateMessage::class,
        DeleteMessage::class,
        CreateReaction::class,
        DeleteReaction::class,
        UpdateStatus::class,
        CreateSubscription::class,
        DeleteSubscription::class,
    ]);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }
});

it('may require approval on any write tool', function (): void {
    $tools = [
        new CreateMessage()->requireApproval(),
        new DeleteMessage()->requireApproval(),
        new CreateSubscription()->requireApproval(),
        new CreateEphemeralMessage()->requireApproval(),
        new CreateTemplateMessage(['order_update'])->requireApproval(),
    ];

    foreach ($tools as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('describes every tool and exposes its parameters', function (): void {
    $tools = [
        ...($this->withinConverse)(fn (): object => Converse::all()),
        new CreateEphemeralMessage,
        new CreateTemplateMessage(['order_update']),
    ];

    $parameters = [];

    foreach ($tools as $tool) {
        expect($tool->description())->not->toBeEmpty();

        $parameters[class_basename($tool)] = array_keys($tool->schema(new JsonSchemaTypeFactory));
    }

    expect($parameters)->toBe([
        'ListMessages' => ['limit', 'before_message_id', 'scope'],
        'ListUsers' => [],
        'GetUser' => ['user_id'],
        'GetChannel' => [],
        'CreateMessage' => ['text'],
        'UpdateMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'CreateReaction' => ['message_id', 'emoji'],
        'DeleteReaction' => ['message_id', 'emoji'],
        'UpdateStatus' => ['status'],
        'CreateSubscription' => [],
        'DeleteSubscription' => [],
        'CreateEphemeralMessage' => ['text'],
        'CreateTemplateMessage' => ['name', 'language', 'parameters'],
    ]);
});
