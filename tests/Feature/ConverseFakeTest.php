<?php

declare(strict_types=1);

use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Conversation;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\State\ConversationStore;
use PHPUnit\Framework\AssertionFailedError;

function directMessage(string $text): Message
{
    return new Message(
        key: new ConversationKey('telegram', 'C1'),
        text: $text,
        author: new Author('U1'),
        isDirectMessage: true,
    );
}

beforeEach(function () {
    $this->fake = Converse::fake();

    Converse::bot('support')
        ->connection('telegram')
        ->onDirectMessage(function (Message $message, Conversation $conversation) {
            $conversation->subscribe();

            $conversation->send('Hello '.$message->text);
            $conversation->send(Card::make('A card')->fallback('card fallback'));
            $conversation->stream(['chunk one ', 'chunk two']);
        });
});

it('records sends and streams for assertions', function () {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('Hello world');
    $this->fake->assertSent('card fallback');
    $this->fake->assertSent(fn ($content, ConversationKey $key) => $key->channel === 'C1');
    $this->fake->assertStreamed('chunk one chunk two');
});

it('fails the assertion when nothing matches', function () {
    Converse::incoming('support', directMessage('world'));

    $this->fake->assertSent('never sent');
})->throws(AssertionFailedError::class);

it('asserts nothing was sent', function () {
    $this->fake->assertNothingSent();

    Converse::incoming('support', directMessage('world'));

    expect(fn () => $this->fake->assertNothingSent())->toThrow(AssertionFailedError::class);
});

it('keeps real side effects like subscriptions observable', function () {
    Converse::incoming('support', directMessage('world'));

    $conversation = new Conversation(
        new ConversationKey('telegram', 'C1'),
        $this->fake,
        app(ConversationStore::class),
    );

    expect($conversation->isSubscribed())->toBeTrue();
});
