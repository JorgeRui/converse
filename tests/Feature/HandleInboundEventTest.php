<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockTimeoutException;
use Laravel\Converse\Conversation;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Message;
use Laravel\Converse\State\ConversationStore;

beforeEach(function () {
    config()->set('converse.connections.telegram.token', 'test-token');

    $this->handled = [];

    Converse::bot('demo')
        ->connection('telegram')
        ->onDirectMessage(function (Message $message, Conversation $conversation) {
            $this->handled[] = $message->text;
        });
});

it('routes a webhook payload through the full pipeline', function () {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('deduplicates redelivered payloads by event id', function () {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('marks an event processed only after its handler succeeds', function () {
    Converse::bot('demo')->onDirectMessage(function (): void {
        throw new RuntimeException('failed');
    });

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(RuntimeException::class, 'failed');

    Converse::bot('demo')->onDirectMessage(function (Message $message): void {
        $this->handled[] = $message->text;
    });

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('retries events instead of dropping them when the conversation is busy', function () {
    $key = new ConversationKey('telegram', '12345');
    config()->set('converse.processing.wait_seconds', 0);

    $lock = app(ConversationStore::class)->lock($key);
    $lock->get();

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(LockTimeoutException::class);

    expect($this->handled)->toBe([]);

    $lock->release();

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});
