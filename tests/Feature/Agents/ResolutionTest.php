<?php

declare(strict_types=1);

use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    SupportAgent::$instances = 0;
    SupportAgent::fake(['Hello!', 'Welcome back!']);
    $this->converse = Converse::fake();
});

it('resolves tenant-specific agents from a closure', function (): void {
    Converse::agent('support', fn (Message $message, Thread $thread): SupportAgent => new SupportAgent)
        ->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
});

it('returns the existing agent bot when it is registered again identically', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class))->toBe($bot);
});

it('returns the existing agent bot when the same handler is attached again', function (): void {
    $bot = Converse::agent('support', SupportAgent::class)->withHandler(MessageHandler::class)->connection('telegram');

    expect(Converse::agent('support', SupportAgent::class)->withHandler(MessageHandler::class))->toBe($bot);
});

it('rejects a second handler on an agent bot', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->withHandler(MessageHandler::class)
        ->withHandler(ReactionHandler::class);
})->throws(InvalidBotException::class, 'already has a handler');

it('rejects a different agent for an existing bot', function (): void {
    Converse::agent('support', SupportAgent::class);
    Converse::agent('support', MemoryAgent::class);
})->throws(InvalidBotException::class, 'already been registered with a different handler');
