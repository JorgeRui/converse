<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Author;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\MessageContext;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Message;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

beforeEach(function () {
    config()->set('converse.connections.telegram.token', 'test-token');

    $this->handled = [];

    Converse::bot('demo')
        ->connection('telegram')
        ->onDirectMessage(function (Message $message, Thread $thread) {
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

it('retries events instead of dropping them when the thread is busy', function () {
    $threadId = new ThreadId('telegram', '12345');
    config()->set('converse.processing.concurrency.wait_seconds', 0);

    $lock = app(ThreadStore::class)->lock($threadId);
    $lock->get();

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(LockTimeoutException::class);

    expect($this->handled)->toBe([]);

    $lock->release();

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('queues overlapping messages and passes skipped messages to the latest handler', function () {
    Bus::fake([ProcessPendingMessages::class]);

    $contexts = [];
    $threadId = new ThreadId('telegram', '12345');
    $manager = app(ConcurrencyManager::class);
    $driver = Converse::connection('telegram');
    $bot = null;

    $bot = Converse::bot('demo')
        ->concurrency('queue')
        ->onDirectMessage(function (Message $message, Thread $thread, MessageContext $context) use (&$bot, &$contexts, $driver, $manager, $threadId): void {
            $this->handled[] = $message->text;
            $contexts[] = $context;

            if ($message->text === 'First') {
                $manager->enqueue($bot, $driver, new Message($threadId, 'Skipped', new Author('1'), isDirectMessage: true, id: '2'));
                $manager->enqueue($bot, $driver, new Message($threadId, 'Latest', new Author('1'), isDirectMessage: true, id: '3'));
            }
        });

    $manager->enqueue($bot, $driver, new Message($threadId, 'First', new Author('1'), isDirectMessage: true, id: '1'));

    Bus::assertNotDispatched(ProcessPendingMessages::class);

    expect($this->handled)->toBe(['First', 'Latest'])
        ->and($contexts)->toHaveCount(2)
        ->and($contexts[0]->skipped)->toBe([])
        ->and($contexts[0]->totalSinceLastHandler)->toBe(1)
        ->and($contexts[1]->skipped)->toHaveCount(1)
        ->and($contexts[1]->skipped[0]->text)->toBe('Skipped')
        ->and($contexts[1]->totalSinceLastHandler)->toBe(2);
});

it('delays the first burst batch by the configured debounce', function () {
    Bus::fake([ProcessPendingMessages::class]);

    $contexts = [];
    $bot = Converse::bot('demo')
        ->concurrency([
            'strategy' => 'burst',
            'debounce' => 750,
        ])
        ->onDirectMessage(function (Message $message, Thread $thread, MessageContext $context) use (&$contexts): void {
            $this->handled[] = $message->text;
            $contexts[] = $context;
        });

    $manager = app(ConcurrencyManager::class);
    $driver = Converse::connection('telegram');
    $threadId = new ThreadId('telegram', '12345');

    $manager->enqueue($bot, $driver, new Message($threadId, 'First', new Author('1'), isDirectMessage: true, id: '1'));
    $manager->enqueue($bot, $driver, new Message($threadId, 'Latest', new Author('1'), isDirectMessage: true, id: '2'));

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->delay !== null);

    (new ProcessPendingMessages('demo', $threadId))->handle($manager);

    expect($this->handled)->toBe(['Latest'])
        ->and($contexts[0]->skipped[0]->text)->toBe('First');
});

it('releases a burst after its processing job fails to dispatch', function () {
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    $bot = Converse::bot('demo')->concurrency(['strategy' => 'burst', 'debounce' => 0]);
    $threadId = new ThreadId('telegram', '12345');

    expect(fn () => app(ConcurrencyManager::class)->enqueue(
        $bot,
        Converse::connection('telegram'),
        new Message($threadId, 'Hello', new Author('1'), isDirectMessage: true, id: '1'),
    ))->toThrow(RuntimeException::class, 'queue unavailable');

    expect(app(ThreadStore::class)->concurrencyState('demo', $threadId))
        ->toMatchArray(['scheduled' => false]);
});
