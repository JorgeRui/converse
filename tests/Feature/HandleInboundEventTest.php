<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\LifecycleHandler;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');

    $this->handled = [];
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
    };

    Converse::bot('demo', DirectMessageHandler::class)
        ->connection('telegram');
});

it('routes a webhook payload through the full pipeline', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('replays the Chat SDK Telegram fixture through the full pipeline', function (): void {
    $fixture = payload('telegram/chat_sdk_replay');
    config()->set('converse.connections.telegram.bot_username', $fixture['botName']);

    HandleInboundEvent::dispatchSync('demo', 'telegram', $fixture['mention']);
    HandleInboundEvent::dispatchSync('demo', 'telegram', $fixture['followUp']);

    expect($this->handled)->toBe([
        '@converse_fixture_bot hello',
        'what can you do?',
    ]);
});

it('deduplicates redelivered payloads by event id', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('processes the same delivery once for each bot sharing a connection', function (): void {
    Converse::bot('sales', DirectMessageHandler::class)->connection('telegram');

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('sales', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there', 'Hello there']);
});

it('does not collapse fake events from different connections', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('slack', 'telegram');
    $manager = app(ConcurrencyManager::class);
    $bot = Converse::bot('demo')->debounce(0);

    $manager->enqueue($bot, Converse::connection('slack'), new Message(
        new ThreadId('slack', 'C1'),
        'Slack',
        new Author('1'),
        isDirectMessage: true,
        id: 'same',
    ));
    $manager->enqueue($bot, Converse::connection('telegram'), new Message(
        new ThreadId('telegram', 'C1'),
        'Telegram',
        new Author('1'),
        isDirectMessage: true,
        id: 'same',
    ));

    expect($this->handled)->toBe(['Slack', 'Telegram']);
});

it('processes a later delivery for the same platform message', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    $payload = payload('telegram/message');
    $payload['update_id'] = 100002;
    $payload['edited_message'] = $payload['message'];
    $payload['edited_message']['text'] = 'Hello again';
    $payload['edited_message']['edit_date'] = 1700000060;
    unset($payload['message']);

    HandleInboundEvent::dispatchSync('demo', 'telegram', $payload);

    expect($this->handled)->toBe(['Hello there', 'Hello again']);
});

it('routes Slack lifecycle fixtures end to end and deduplicates redeliveries', function (): void {
    config()->set('converse.connections.slack.bot_token', 'test-token');
    $handled = [];
    LifecycleHandler::$callback = function (string $route, MessageUpdated|MessageDeleted $event) use (&$handled): void {
        $handled[] = [$route, $event::class, $event->thread()->threadId->thread];
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('slack');

    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_changed'));
    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_changed'));
    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_deleted'));

    expect($handled)->toBe([
        ['updated', MessageUpdated::class, '1700000000.000100'],
        ['deleted', MessageDeleted::class, '1700000000.000100'],
    ]);
});

it('marks an event processed only after its handler succeeds', function (): void {
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('failed');
    };

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(RuntimeException::class, 'failed');

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
    };

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('retries events instead of dropping them when the thread is busy', function (): void {
    $threadId = new ThreadId('telegram', '12345');
    config()->set('converse.processing.lock_wait', 0);

    $lock = app(ThreadCoordinator::class)->lock($threadId);
    $lock->get();

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(LockTimeoutException::class)
        ->and($this->handled)->toBeEmpty();

    $lock->release();

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('drains messages queued while a handler is running', function (): void {
    $contexts = [];
    $threadId = new ThreadId('telegram', '12345');
    $manager = app(ConcurrencyManager::class);
    $driver = Converse::connection('telegram');

    $bot = Converse::bot('demo')->debounce(0);
    DirectMessageHandler::$callback = function (Message $message) use (&$bot, &$contexts, $driver, $manager, $threadId): void {
        $this->handled[] = $message->text;
        $contexts[] = $message->skipped;

        if ($message->text === 'First') {
            $manager->enqueue($bot, $driver, new Message($threadId, 'Skipped', new Author('1'), isDirectMessage: true, id: '2'));
            $manager->enqueue($bot, $driver, new Message($threadId, 'Latest', new Author('1'), isDirectMessage: true, id: '3'));
        }
    };

    $manager->enqueue($bot, $driver, new Message($threadId, 'First', new Author('1'), isDirectMessage: true, id: '1'));

    expect($this->handled)->toBe(['First', 'Latest'])
        ->and($contexts)->toHaveCount(2)
        ->and($contexts[0])->toBeEmpty()
        ->and($contexts[1])->toHaveCount(1)
        ->and($contexts[1][0]->text)->toBe('Skipped');
});

it('delays the first batch by the configured debounce', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $contexts = [];
    $bot = Converse::bot('demo')->debounce(2);
    DirectMessageHandler::$callback = function (Message $message) use (&$contexts): void {
        $this->handled[] = $message->text;
        $contexts[] = $message->skipped;
    };

    $manager = app(ConcurrencyManager::class);
    $driver = Converse::connection('telegram');
    $threadId = new ThreadId('telegram', '12345');

    $manager->enqueue($bot, $driver, new Message($threadId, 'First', new Author('1'), isDirectMessage: true, id: '1'));
    $manager->enqueue($bot, $driver, new Message($threadId, 'Latest', new Author('1'), isDirectMessage: true, id: '2'));

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->delay !== null);

    $owner = app(ThreadCoordinator::class)->concurrencyState('demo', $threadId)['owner'];
    new ProcessPendingMessages('demo', $threadId, $owner)->handle($manager);

    expect($this->handled)->toBe(['Latest'])
        ->and($contexts[0][0]->text)->toBe('First');
});

it('bounds the pending job with the configured timeout', function (): void {
    config()->set('converse.processing.timeout', 120);

    expect(new ProcessPendingMessages('demo', new ThreadId('telegram', '12345'))->timeout)->toBe(120);
});

it('ignores stale pending jobs after a newer generation is scheduled', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $manager = app(ConcurrencyManager::class);
    $store = app(ThreadCoordinator::class);
    $bot = Converse::bot('demo')->debounce(0);
    $driver = Converse::connection('telegram');
    $threadId = new ThreadId('telegram', '12345');

    $manager->enqueue($bot, $driver, new Message($threadId, 'First', new Author('1'), isDirectMessage: true, id: '1'));
    $firstOwner = $store->concurrencyState('demo', $threadId)['owner'];
    $stale = new ProcessPendingMessages('demo', $threadId, $firstOwner);
    $manager->release('demo', $threadId, $firstOwner);

    $manager->enqueue($bot, $driver, new Message($threadId, 'Latest', new Author('1'), isDirectMessage: true, id: '2'));
    $secondOwner = $store->concurrencyState('demo', $threadId)['owner'];

    $stale->handle($manager);
    $stale->failed(null);

    expect($store->concurrencyState('demo', $threadId))
        ->toMatchArray(['scheduled' => true, 'owner' => $secondOwner])
        ->and(app(ConversationStore::class)->pendingMessages('demo', $threadId))->toHaveCount(2)
        ->and($this->handled)->toBeEmpty();

    new ProcessPendingMessages('demo', $threadId, $secondOwner)->handle($manager);

    expect($this->handled)->toBe(['Latest']);
});

it('allows only one delivery of a pending job to claim its generation', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $manager = app(ConcurrencyManager::class);
    $store = app(ThreadCoordinator::class);
    $bot = Converse::bot('demo')->debounce(0);
    $driver = Converse::connection('telegram');
    $threadId = new ThreadId('telegram', '12345');

    $manager->enqueue($bot, $driver, new Message($threadId, 'Only once', new Author('1'), isDirectMessage: true, id: '1'));
    $owner = $store->concurrencyState('demo', $threadId)['owner'];
    $job = new ProcessPendingMessages('demo', $threadId, $owner);

    $state = $store->concurrencyState('demo', $threadId);
    $state['claimed'] = true;
    $store->putConcurrencyState('demo', $threadId, $state);

    $job->handle($manager);

    expect($this->handled)->toBeEmpty()
        ->and(app(ConversationStore::class)->pendingMessages('demo', $threadId))->toHaveCount(1);
});

it('processes tokenless pending state without dropping messages', function (): void {
    $store = app(ThreadCoordinator::class);
    $threadId = new ThreadId('telegram', '12345');
    $message = new Message($threadId, 'Legacy', new Author('1'), isDirectMessage: true, id: 'legacy');

    app(ConversationStore::class)->appendUserMessage('demo', $message);
    $store->putConcurrencyState('demo', $threadId, ['scheduled' => true, 'claimed' => false, 'owner' => null]);

    new ProcessPendingMessages('demo', $threadId)->handle(app(ConcurrencyManager::class));

    expect($this->handled)->toBe(['Legacy'])
        ->and(app(ConversationStore::class)->pendingMessages('demo', $threadId))->toBeEmpty()
        ->and($store->concurrencyState('demo', $threadId)['scheduled'])->toBeFalse();
});

it('releases a batch after its processing job fails to dispatch', function (): void {
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    $bot = Converse::bot('demo')->debounce(0);
    $threadId = new ThreadId('telegram', '12345');

    expect(fn () => app(ConcurrencyManager::class)->enqueue(
        $bot,
        Converse::connection('telegram'),
        new Message($threadId, 'Hello', new Author('1'), isDirectMessage: true, id: '1'),
    ))->toThrow(RuntimeException::class, 'queue unavailable')
        ->and(app(ThreadCoordinator::class)->concurrencyState('demo', $threadId))->toMatchArray(['scheduled' => false]);
});
