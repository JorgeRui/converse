<?php

declare(strict_types=1);

use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\Slack\CreateEphemeralMessage;
use Laravel\Converse\Ai\Tools\UpdateMessage;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ShadowedListMessages;
use Laravel\Converse\Tests\Fixtures\ToolAgent;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    ToolAgent::$declared = [];
    ToolAgent::$resolved = [];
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
        'CreateMessage', 'UpdateMessage', 'DeleteMessage', 'CreateReaction', 'DeleteReaction', 'UpdateStatus',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('keeps the tools the agent declares and injects each converse tool once', function (): void {
    ToolAgent::$declared = [CreateEphemeralMessage::class, DeleteMessage::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'CreateEphemeralMessage', 'DeleteMessage',
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateMessage', 'UpdateMessage', 'CreateReaction', 'DeleteReaction', 'UpdateStatus',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('drops the injected tools the bot excludes', function (): void {
    Converse::agent('support', ToolAgent::class)
        ->withoutTools(DeleteMessage::class, UpdateMessage::class)
        ->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->not->toContain('DeleteMessage')
        ->and(ToolAgent::$resolved)->not->toContain('UpdateMessage')
        ->and(ToolAgent::$resolved)->toContain('CreateMessage');
});

it('leaves an excluded tool the agent declares itself', function (): void {
    ToolAgent::$declared = [DeleteMessage::class];

    Converse::agent('support', ToolAgent::class)
        ->withoutTools(DeleteMessage::class)
        ->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'DeleteMessage',
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateMessage', 'UpdateMessage', 'CreateReaction', 'DeleteReaction', 'UpdateStatus',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('injects a converse tool only once when the agent declares one under the same name', function (): void {
    ToolAgent::$declared = [ShadowedListMessages::class];

    Converse::agent('support', ToolAgent::class)->connection('telegram');

    ($this->mention)();

    expect(ToolAgent::$resolved)->toBe([
        'ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'GetAttachment',
        'CreateMessage', 'UpdateMessage', 'DeleteMessage', 'CreateReaction', 'DeleteReaction', 'UpdateStatus',
        'CreateSubscription', 'DeleteSubscription',
    ]);
});

it('rejects excluding tools on a bot without an agent', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('telegram')->withoutTools(DeleteMessage::class);
})->throws(InvalidBotException::class, 'Bot [support] has no agent.');

it('rejects excluding a class that is not a tool', function (): void {
    Converse::agent('support', ToolAgent::class)->withoutTools('App\Ai\Tools\DeleteMesage');
})->throws(InvalidBotException::class, 'Bot [support] cannot exclude [App\Ai\Tools\DeleteMesage], which is not a Laravel AI tool.');
