<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

it('sends native ephemeral messages to the thread author', function () {
    $driver = new NativeEphemeralThreadDriver(['name' => 'slack']);
    $thread = new Thread(new ThreadId('slack', 'C1', 'T1'), $driver, app(ThreadStore::class), new Author('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($message->id)->toBe('ephemeral-1')
        ->and($driver->ephemeral)->toHaveCount(1)
        ->and($driver->ephemeral[0]['to']->id)->toBe('U1')
        ->and($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('falls back to a direct message when ephemeral messages are unsupported', function () {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'C1', 'T1'), $driver, app(ThreadStore::class), new Author('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($driver->opened)->toBe(['U1'])
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId']->connection)->toBe('telegram')
        ->and($driver->sent[0]['threadId']->channel)->toBe('direct-U1')
        ->and($driver->sent[0]['content'])->toBe('Private')
        ->and($message->threadId)->toEqual($driver->sent[0]['threadId']);
});

it('uses the current direct message when ephemeral messages are unsupported', function () {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'U1'), $driver, app(ThreadStore::class), directMessage: true);

    $thread->sendEphemeral('Private');

    expect($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId'])->toEqual($thread->threadId);
});

it('requires an author when an ephemeral message must open a direct message', function () {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'C1'), $driver, app(ThreadStore::class));

    expect(fn () => $thread->sendEphemeral('Private'))
        ->toThrow(RuntimeException::class, 'Cannot send an ephemeral message without a recipient.');

    expect($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('throws rather than posting publicly when direct messages are unsupported', function () {
    $driver = new ThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ThreadStore::class), new Author('U1'));

    expect(fn () => $thread->sendEphemeral('Private'))
        ->toThrow(RuntimeException::class, 'The [custom] connection does not support ephemeral messages or direct messages.');

    expect($driver->sent)->toBeEmpty();
});

it('deletes messages and removes reactions through supported drivers', function () {
    $driver = new MutableThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ThreadStore::class));
    $message = new SentMessage($thread->threadId, 'M1');

    $thread->delete($message);
    $thread->removeReaction($message, Emoji::ThumbsUp);

    expect($driver->deleted)->toBe([$message])
        ->and($driver->removedReactions)->toBe([[$message, Emoji::ThumbsUp]]);
});

it('rejects unavailable message mutations', function () {
    $driver = new ThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ThreadStore::class));
    $message = new SentMessage($thread->threadId, 'M1');

    expect(fn () => $thread->delete($message))
        ->toThrow(RuntimeException::class, 'The [custom] connection does not support deleting messages.')
        ->and(fn () => $thread->removeReaction($message, Emoji::ThumbsUp))
        ->toThrow(RuntimeException::class, 'The [custom] connection does not support reactions.');
});

class ThreadDriver extends Driver
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string}> */
    public array $sent = [];

    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $this->sent[] = compact('threadId', 'content');

        return new SentMessage($threadId, 'sent-'.count($this->sent));
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}

class DirectMessageThreadDriver extends ThreadDriver implements SupportsDirectMessages
{
    /** @var array<int, string> */
    public array $opened = [];

    public function openDirectMessage(string $recipient): ThreadId
    {
        $this->opened[] = $recipient;

        return new ThreadId('driver-connection', 'direct-'.$recipient);
    }
}

class NativeEphemeralThreadDriver extends DirectMessageThreadDriver implements SupportsEphemeralMessages
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, to: Author}> */
    public array $ephemeral = [];

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage
    {
        $this->ephemeral[] = compact('threadId', 'content', 'to');

        return new SentMessage($threadId, 'ephemeral-'.count($this->ephemeral));
    }
}

class MutableThreadDriver extends ThreadDriver implements SupportsMessageDeletion, SupportsReactions
{
    /** @var array<int, SentMessage> */
    public array $deleted = [];

    /** @var array<int, array{SentMessage, Emoji|string}> */
    public array $removedReactions = [];

    public function delete(SentMessage $message): void
    {
        $this->deleted[] = $message;
    }

    public function react(SentMessage $message, Emoji|string $emoji): void {}

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->removedReactions[] = [$message, $emoji];
    }
}
