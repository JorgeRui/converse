<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use PHPUnit\Framework\AssertionFailedError;

function directMessage(string $text): Message
{
    return new Message(
        thread: new Thread('telegram', 'C1'),
        text: $text,
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
        isDirectMessage: true,
    );
}

beforeEach(function (): void {
    $this->fake = Converse::fake();
    DirectMessageHandler::$callback = function (Message $message): void {
        $thread = $message->thread();
        $thread->subscribe();

        $thread->send('Hello '.$message->text());
        $thread->send(Card::make('A card')->withFallback('card fallback'));
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram');
});

it('records sends for assertions', function (): void {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('Hello world');
    $this->fake->assertSent('card fallback');
    $this->fake->assertSent(fn ($content, Thread $thread): bool => $thread->channel()->id() === 'C1');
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
    new Thread('telegram', 'C9', '42')->send('Deploy finished');

    $this->fake->assertSent(fn ($content, Thread $thread): bool => $content === 'Deploy finished'
        && $thread->channel()->id() === 'C9'
        && $thread->thread() === '42');
});

it('posts a message through an active channel', function (): void {
    new Thread('telegram', 'C9')->send('Deploy finished');

    $this->fake->assertSent(fn ($content, Thread $thread): bool => $content === 'Deploy finished'
        && $thread->channel()->id() === 'C9'
        && $thread->thread() === null);
});

it('keeps real side effects like subscriptions observable', function (): void {
    Converse::incoming('support', directMessage('world'));

    $thread = Converse::bot('support')->thread('telegram', 'C1');

    expect($thread->isSubscribed())->toBeTrue();
});

it('verifies any request and yields no inbound events', function (): void {
    $fake = Converse::fake();

    expect($fake->verify(Request::create('/converse/slack', 'POST')))->toBeTrue()
        ->and(iterator_to_array($fake->events(payload('slack/app_mention'))))->toBeEmpty();
});
