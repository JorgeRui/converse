<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\CreateCard;
use Laravel\Converse\Ai\Tools\CreateMessage;
use Laravel\Converse\Ai\Tools\CreateReaction;
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Ai\Tools\DeleteSubscription;
use Laravel\Converse\Ai\Tools\GetAttachment;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\Ai\Tools\UpdateCard;
use Laravel\Converse\Ai\Tools\UpdateMessage;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $this->withinConverse = fn (Closure $callback): mixed => $context->for($thread, $callback);
});

it('registers no tools outside a converse agent run', function (): void {
    expect(Converse::tools()->threadContext())->toBeEmpty()
        ->and(Converse::tools()->messaging())->toBeEmpty()
        ->and(Converse::tools())->toBeEmpty();
});

it('keeps the outer context active after a nested run', function (): void {
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function () use ($context, $thread): void {
        $context->for($thread, fn (): true => true);

        expect(Converse::tools()->threadContext())->not->toBeEmpty();
    });

    expect(Converse::tools()->threadContext())->toBeEmpty();
});

it('collects the read-only thread context tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->threadContext());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        GetAttachment::class,
    ]);
});

it('collects the messaging tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateMessage::class,
        UpdateMessage::class,
        DeleteMessage::class,
        UpdateStatus::class,
    ]);
});

it('collects the card tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->cards());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateCard::class,
        UpdateCard::class,
    ]);
});

it('keeps the card tools out of the default set', function (): void {
    expect(Toolset::default())->not->toContain(CreateCard::class, UpdateCard::class);
});

it('collects the reaction tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->reaction());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateReaction::class,
        DeleteReaction::class,
    ]);
});

it('collects every platform agnostic tool and runs them without approval', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        GetAttachment::class,
        CreateMessage::class,
        UpdateMessage::class,
        DeleteMessage::class,
        UpdateStatus::class,
        CreateCard::class,
        UpdateCard::class,
        CreateReaction::class,
        DeleteReaction::class,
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
    ];

    foreach ($tools as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('describes every tool and exposes its parameters', function (): void {
    $tools = [
        ...($this->withinConverse)(fn (): object => Converse::tools()),
        new CreateEphemeralMessage,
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
        'GetAttachment' => ['attachment_id'],
        'CreateMessage' => ['text'],
        'UpdateMessage' => ['message_id', 'text'],
        'DeleteMessage' => ['message_id'],
        'UpdateStatus' => ['status'],
        'CreateCard' => ['title', 'subtitle', 'fallback', 'elements', 'raw_slack', 'raw_telegram'],
        'UpdateCard' => ['message_id', 'title', 'subtitle', 'fallback', 'elements', 'raw_slack', 'raw_telegram'],
        'CreateReaction' => ['message_id', 'emoji'],
        'DeleteReaction' => ['message_id', 'emoji'],
        'CreateSubscription' => [],
        'DeleteSubscription' => [],
        'CreateEphemeralMessage' => ['text'],
    ]);
});

it('collects the subscription tools', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->subscriptions());

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateSubscription::class,
        DeleteSubscription::class,
    ]);
});

it('drops the tools an agent excludes from a set', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->without(DeleteMessage::class, UpdateMessage::class));

    expect($tools->map(fn (object $tool): string => $tool::class)->all())->toBe([
        CreateMessage::class,
        UpdateStatus::class,
    ]);
});

it('requires approval on the named tools of a set', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->requireApproval(DeleteMessage::class));

    $approvals = $tools->whereInstanceOf(Approvable::class)->mapWithKeys(fn (object $tool): array => [
        class_basename($tool) => $tool->shouldRequestApproval(new Request) !== null,
    ])->all();

    expect($approvals)->toBe([
        'CreateMessage' => false,
        'UpdateMessage' => false,
        'DeleteMessage' => true,
    ]);
});

it('requires approval on every approvable tool of a set when none are named', function (): void {
    $tools = ($this->withinConverse)(fn (): object => Converse::tools()->messaging()->requireApproval());

    expect($tools)->toHaveCount(4);

    foreach ($tools->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});

it('derives a new toolset instead of rewriting the tools it was given', function (): void {
    [$original, $approved] = ($this->withinConverse)(function (): array {
        $original = Converse::tools()->messaging();

        return [$original, $original->requireApproval()];
    });

    foreach ($original->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->toBeNull();
    }

    foreach ($approved->whereInstanceOf(Approvable::class) as $tool) {
        expect($tool->shouldRequestApproval(new Request))->not->toBeNull();
    }
});
