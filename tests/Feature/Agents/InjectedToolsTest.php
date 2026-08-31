<?php

declare(strict_types=1);

use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ShadowedListMessages;
use Laravel\Converse\Tests\Fixtures\ToolAgent;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    ToolAgent::$declared = [];
    ToolAgent::$resolved = [];
    ToolAgent::$ran = null;
    Converse::fake();

    $this->mention = function (): void {
        Converse::incoming('support', new Message(
            new ThreadId('telegram', 'C1', 'T1'),
            'hello',
            new User('U1'),
            new DateTimeImmutable,
            isDirectMessage: true,
        ));
    };
});

it('gives the agent the default toolset without declaring it', function (): void {
    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateReaction', 'DeleteReaction',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('keeps the tools the agent declares and injects each converse tool once', function (): void {
    ToolAgent::$declared = [CreateEphemeralMessage::class, DeleteReaction::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'CreateEphemeralMessage', 'DeleteReaction',
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateReaction',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('drops the injected tools the bot excludes', function (): void {
    Converse::agent('support', ToolAgent::class)
        ->withoutTools([DeleteReaction::class, CreateSubscription::class])
        ->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateReaction', 'DeleteSubscription',
    ]);
});

it('injects a converse tool only once when the agent declares one under the same name', function (): void {
    ToolAgent::$declared = [ShadowedListMessages::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages',
        'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateReaction', 'DeleteReaction',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('keeps the agent serializable after injecting the tools', function (): void {
    Converse::agent('support', fn (): ToolAgent => new ToolAgent)->connection('telegram');

    ($this->mention)();

    expect(fn (): string => serialize(ToolAgent::$ran))->not->toThrow(Exception::class);
});
