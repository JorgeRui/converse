<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\ThreadId;

it('opens a direct message thread for a platform user', function (): void {
    $fake = Converse::fake();

    $thread = Converse::sendDirectMessage('telegram', new Author('12345', name: 'Jane'));

    expect($thread->connection())->toBe('telegram')
        ->and($thread->isDirectMessage())->toBeTrue()
        ->and($thread->author?->id)->toBe('12345')
        ->and($thread->author?->name)->toBe('Jane');

    $fake->assertNothingSent();

    $thread->send('Hello Jane');

    $fake->assertDirectMessageSent('telegram', '12345', 'Hello Jane');
});

it('creates an author for string recipients', function (): void {
    Converse::fake();

    $thread = Converse::sendDirectMessage('telegram', '12345');

    expect($thread->author?->id)->toBe('12345');
});

it('marks inbound direct message threads as direct', function (): void {
    Converse::fake();
    DirectMessageHandler::$callback = function (Message $message): void {
        expect($message->thread()->isDirectMessage())->toBeTrue();
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram')
        ->debounce(0);

    Converse::incoming('support', new Message(
        new ThreadId('telegram', '12345'),
        'hello',
        new Author('12345'),
        isDirectMessage: true,
    ));
});

it('rejects direct messages on unsupported connections', function (): void {
    config()->set('converse.connections.unsupported', ['driver' => 'unsupported']);

    Converse::extend('unsupported', fn ($app, array $config): UnsupportedDirectMessageDriver => new UnsupportedDirectMessageDriver($config));

    Converse::sendDirectMessage('unsupported', 'user-1');
})->throws(RuntimeException::class, 'The [unsupported] connection does not support direct messages.');

class UnsupportedDirectMessageDriver extends Driver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($threadId, '1');
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}
