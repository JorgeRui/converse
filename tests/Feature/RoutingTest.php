<?php

declare(strict_types=1);

use Laravel\Converse\Action;
use Laravel\Converse\Author;
use Laravel\Converse\Command;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

function message(array $overrides = []): Message
{
    return new Message(
        threadId: $overrides['threadId'] ?? new ThreadId('telegram', 'C1', 'T1'),
        text: $overrides['text'] ?? 'hello',
        author: $overrides['author'] ?? new Author('U1'),
        isMention: $overrides['isMention'] ?? false,
        isDirectMessage: $overrides['isDirectMessage'] ?? false,
    );
}

beforeEach(function () {
    Converse::fake();

    $this->handled = [];

    $record = fn (string $name) => function () use ($name) {
        $this->handled[] = $name;
    };

    Converse::bot('support')
        ->connection('telegram')
        ->onDirectMessage($record('dm'))
        ->onSubscribedMessage($record('subscribed'))
        ->onMention($record('mention'))
        ->onMessage('/deploy (.*)/', $record('pattern'))
        ->onAction('approve-refund', $record('action'))
        ->onReaction(['thumbs_up', 'thumbs_down'], $record('reaction'))
        ->onCommand('/status', $record('command'));
});

it('routes direct messages ahead of everything else', function () {
    Converse::incoming('support', message(['isDirectMessage' => true, 'isMention' => true]));

    expect($this->handled)->toBe(['dm']);
});

it('routes subscribed threads ahead of mentions', function () {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    app(ThreadStore::class)->subscribe($threadId);

    Converse::incoming('support', message(['threadId' => $threadId, 'isMention' => true]));

    expect($this->handled)->toBe(['subscribed']);
});

it('routes new mentions ahead of patterns', function () {
    Converse::incoming('support', message(['isMention' => true, 'text' => 'deploy api please']));

    expect($this->handled)->toBe(['mention']);
});

it('routes pattern matches last', function () {
    Converse::incoming('support', message(['text' => 'deploy api to production']));

    expect($this->handled)->toBe(['pattern']);
});

it('ignores unmatched messages', function () {
    Converse::incoming('support', message());

    expect($this->handled)->toBe([]);
});

it('routes every unhandled event to the fallback handler', function () {
    Converse::bot('fallback')
        ->connection('telegram')
        ->fallback(function (Message|Action|Reaction|Command $event, Thread $thread): void {
            $this->handled[] = $event::class;
        });

    Converse::incoming('fallback', message());
    Converse::incoming('fallback', new Action(
        threadId: new ThreadId('telegram', 'C1'),
        actionId: 'unknown',
        author: new Author('U1'),
    ));
    Converse::incoming('fallback', new Reaction(
        threadId: new ThreadId('telegram', 'C1'),
        emoji: 'wave',
        author: new Author('U1'),
    ));
    Converse::incoming('fallback', new Command(
        threadId: new ThreadId('telegram', 'C1'),
        command: 'unknown',
        author: new Author('U1'),
    ));

    expect($this->handled)->toBe([
        Message::class,
        Action::class,
        Reaction::class,
        Command::class,
    ]);
});

it('prefers explicit handlers over the fallback handler', function () {
    Converse::bot('fallback')
        ->connection('telegram')
        ->onAction('approve-refund', function (): void {
            $this->handled[] = 'action';
        })
        ->fallback(function (): void {
            $this->handled[] = 'fallback';
        });

    Converse::incoming('fallback', new Action(
        threadId: new ThreadId('telegram', 'C1'),
        actionId: 'approve-refund',
        author: new Author('U1'),
    ));

    expect($this->handled)->toBe(['action']);
});

it('never dispatches the bot\'s own messages', function () {
    Converse::incoming('support', message([
        'isDirectMessage' => true,
        'author' => new Author('B1', isBot: true),
    ]));

    expect($this->handled)->toBe([]);
});

it('routes actions by identifier', function () {
    Converse::incoming('support', new Action(
        threadId: new ThreadId('telegram', 'C1'),
        actionId: 'approve-refund',
        author: new Author('U1'),
        value: '1042',
    ));

    expect($this->handled)->toBe(['action']);
});

it('routes reactions by emoji', function () {
    Converse::incoming('support', new Reaction(
        threadId: new ThreadId('telegram', 'C1'),
        emoji: 'thumbs_up',
        author: new Author('U1'),
    ));

    expect($this->handled)->toBe(['reaction']);
});

it('routes commands by name, ignoring the leading slash', function () {
    Converse::incoming('support', new Command(
        threadId: new ThreadId('telegram', 'C1'),
        command: 'status',
        author: new Author('U1'),
    ));

    expect($this->handled)->toBe(['command']);
});

it('resolves invokable class handlers from the container', function () {
    Converse::bot('classy')->connection('telegram')->onDirectMessage(RecordingHandler::class);

    Converse::incoming('classy', message(['isDirectMessage' => true]));

    expect(RecordingHandler::$handled)->toBeTrue();
});

class RecordingHandler
{
    public static bool $handled = false;

    public function __invoke(Message $message, Thread $thread): void
    {
        static::$handled = true;
    }
}
