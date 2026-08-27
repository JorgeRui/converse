<?php

declare(strict_types=1);

use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    SupportAgent::$instances = 0;
    SupportAgent::fake(['Hello!', 'Welcome back!']);
    DirectMessageHandler::$callback = null;
    FallbackHandler::$callback = null;
    MessageHandler::$callback = null;
    ReactionHandler::$handled = [];
    $this->converse = Converse::fake();
});

it('rejects an agent class on a classic bot', function (): void {
    Converse::bot('support', SupportAgent::class);
})->throws(LogicException::class, 'may not register an agent');

it('rejects an agent closure on a classic bot', function (): void {
    Converse::bot('support', fn (): SupportAgent => new SupportAgent);
})->throws(LogicException::class, 'may not register an agent');

it('prefers a catch-all message handler over the agent', function (): void {
    $handled = false;
    MessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class)->withHandler(MessageHandler::class)
        ->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('prefers explicit handlers over the agent', function (): void {
    $handled = false;
    DirectMessageHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class)->withHandler(DirectMessageHandler::class)
        ->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect($handled)->toBeTrue();

    SupportAgent::assertNeverPrompted();
});

it('runs the fallback only when the agent does not handle the message', function (): void {
    $handled = false;
    FallbackHandler::$callback = function () use (&$handled): void {
        $handled = true;
    };

    Converse::agent('support', SupportAgent::class)->withHandler(FallbackHandler::class)
        ->connection('telegram');

    Converse::incoming('support', new Message(new ThreadId('telegram', 'C1', 'T1'), 'hello', new Author('U1'), new DateTimeImmutable));

    expect($handled)->toBeTrue();

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
});

it('accepts multiple drivers and answers direct messages with one complete message', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->connection('slack', 'telegram', 'whatsapp');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));
    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'again',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));
    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nagain\n</content>"));

    $this->converse->assertSent('Hello!');

    expect($this->converse->streamed)->toBeEmpty()
        ->and(SupportAgent::$instances)->toBe(2);
});

it('runs the agent on mentions without subscribing the thread', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', new Message($threadId, 'hello', new Author('U1'), new DateTimeImmutable, isMention: true));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nhello\n</content>"));

    expect(app(ConversationStore::class)->isSubscribed($threadId, 'support'))->toBeFalse();

    Converse::incoming('support', new Message($threadId, 'follow up', new Author('U1'), new DateTimeImmutable));

    SupportAgent::assertNotPrompted('follow up');
});

it('subscribes mentioned threads when opted in', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    Converse::agent('support', SupportAgent::class)->connection('telegram')->subscribeMentions();

    Converse::incoming('support', new Message($threadId, 'hello', new Author('U1'), new DateTimeImmutable, isMention: true));

    expect(app(ConversationStore::class)->isSubscribed($threadId, 'support'))->toBeTrue();
});

it('drops plain channel messages by default', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(new ThreadId('telegram', 'C1', 'T1'), 'hello', new Author('U1'), new DateTimeImmutable));

    SupportAgent::assertNeverPrompted();
    $this->converse->assertNothingSent();
});

it('drops reactions and actions by default', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', new Reaction(new ThreadId('telegram', 'C1', 'T1'), '👍', new Author('U1')));

    SupportAgent::assertNeverPrompted();
});

it('routes subscribed follow-ups when mention subscriptions are opted in', function (): void {
    Converse::agent('support', SupportAgent::class)
        ->connection('telegram')
        ->subscribeMentions();

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isMention: true,
    ));
    Converse::incoming('support', new Message(new ThreadId('telegram', 'C1', 'T1'), 'follow up', new Author('U1'), new DateTimeImmutable));

    SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "<content>\nfollow up\n</content>"));
});

it('handles reactions manually through a handler class', function (): void {
    Converse::agent('support', SupportAgent::class)->withHandler(ReactionHandler::class)->connection('telegram');

    Converse::incoming('support', new Reaction(new ThreadId('telegram', 'C1', 'T1'), '👍', new Author('U1')));

    expect(ReactionHandler::$handled)->toHaveCount(1);

    SupportAgent::assertNeverPrompted();
});

it('updates the typing status while running', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new ThreadId('telegram', 'C1', 'T1'),
        'hello',
        new Author('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect($this->converse->typings)->not->toBeEmpty()
        ->and($this->converse->typings[0]['status'])->toBeNull();
});
