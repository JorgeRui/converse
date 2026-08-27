<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;
use PHPUnit\Framework\AssertionFailedError;

function directMessage(string $text): Message
{
    return new Message(
        threadId: new ThreadId('telegram', 'C1'),
        text: $text,
        author: new Author('U1'),
        sentAt: new DateTimeImmutable,
        isDirectMessage: true,
    );
}

beforeEach(function (): void {
    $this->fake = Converse::fake();
    DirectMessageHandler::$callback = function (Message $message): void {
        $thread = $message->thread();
        $thread->subscribe();

        $thread->send('Hello '.$message->text);
        $thread->send(Card::make('A card')->fallback('card fallback'));
        $thread->stream(['chunk one ', 'chunk two']);
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram');
});

it('records sends and streams for assertions', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('Hello world');
    $this->fake->assertSent('card fallback');
    $this->fake->assertSent(fn ($content, ThreadId $threadId): bool => $threadId->channel === 'C1');
    $this->fake->assertStreamed('chunk one chunk two');
});

it('fails the assertion when nothing matches', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('never sent');
})->throws(AssertionFailedError::class);

it('asserts nothing was sent', function (): void {
    $this->fake->assertNothingSent();

    Converse::incoming('support', directMessage('world'));

    expect(fn () => $this->fake->assertNothingSent())->toThrow(AssertionFailedError::class);
});

it('posts into a thread without an inbound event', function (): void {
    Converse::threadFor(new ThreadId('telegram', 'C9', '42'))->send('Deploy finished');

    $this->fake->assertSent(fn ($content, ThreadId $threadId): bool => $content === 'Deploy finished'
        && $threadId->channel === 'C9'
        && $threadId->thread === '42');
});

it('posts a message through an active channel', function (): void {
    app(BotRegistrar::class)->channelFor(new ChannelId('telegram', 'C9'))->send('Deploy finished');

    $this->fake->assertSent(fn ($content, ThreadId $threadId): bool => $content === 'Deploy finished'
        && $threadId->channel === 'C9'
        && $threadId->thread === null);
});

it('keeps real side effects like subscriptions observable', function (): void {
    Converse::incoming('support', directMessage('world'));

    $thread = Converse::bot('support')->thread('telegram', 'C1');

    expect($thread->isSubscribed())->toBeTrue();
});

it('records templates and read receipts through thread capabilities', function (): void {
    $thread = Converse::threadFor(new ThreadId('whatsapp', '15551234567'));

    $thread->sendTemplate('appointment_reminder', 'en');
    $thread->markAsRead('wamid.inbound-1');

    $this->fake->assertTemplateSent('appointment_reminder', 'en');
    $this->fake->assertMarkedAsRead('wamid.inbound-1');
});
