<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    Converse::fake();

    $this->threadId = new ThreadId('telegram', '12345');
    $this->handled = [];
    $this->skipped = [];

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
        $this->skipped[] = collect($message->skipped)->pluck('text')->all();
    };

    $this->bot = Converse::bot('demo', DirectMessageHandler::class)->connection('telegram');

    $this->manager = app(ConcurrencyManager::class);
});

function queued(ThreadId $threadId, string $text, string $id): Message
{
    return new Message($threadId, $text, new Author('1'), isDirectMessage: true, id: $id);
}

function turn(string $bot, ThreadId $threadId): void
{
    new ProcessPendingMessages($bot, $threadId)->handle(test()->manager);
    new ProcessPendingMessages($bot, $threadId, 1)->handle(test()->manager);
}

it('collects queued messages into one turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->enqueue($this->bot, queued($this->threadId, 'First', '1'));
    $this->manager->enqueue($this->bot, queued($this->threadId, 'Second', '2'));
    $this->manager->enqueue($this->bot, queued($this->threadId, 'Third', '3'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);

    turn('demo', $this->threadId);

    expect($this->handled)->toBe(['Third'])
        ->and($this->skipped[0])->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Processed)->count())->toBe(3);
});

it('collects a batch in send order when workers append out of order', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $sent = ['First' => '1700000000.000100', 'Second' => '1700000000.000200', 'Third' => '1700000000.000300'];

    foreach (['Second', 'Third', 'First'] as $text) {
        $this->manager->enqueue($this->bot, new Message(
            $this->threadId,
            $text,
            new Author('1'),
            isDirectMessage: true,
            id: $sent[$text],
            sentAt: DateTimeImmutable::createFromFormat('U.u', $sent[$text]),
        ));
    }

    turn('demo', $this->threadId);

    expect($this->handled)->toBe(['Third'])
        ->and($this->skipped[0])->toBe(['First', 'Second']);
});

it('drains messages that arrive while a handler is running', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
        $this->skipped[] = collect($message->skipped)->pluck('text')->all();

        if ($message->text === 'First') {
            $this->manager->enqueue($this->bot, queued($this->threadId, 'Second', '2'));
        }
    };

    $this->manager->enqueue($this->bot, queued($this->threadId, 'First', '1'));

    expect($this->handled)->toBe(['First', 'Second'])
        ->and($this->skipped)->toBe([[], []]);
});

it('refuses a duplicate delivery while a queued turn is running', function (): void {
    Bus::fake([ProcessPendingMessages::class]);
    config()->set('converse.processing.lock_wait', 0);

    $duplicate = null;
    DirectMessageHandler::$callback = function (Message $message) use (&$duplicate): void {
        $this->handled[] = $message->text;

        try {
            new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);
        } catch (LockTimeoutException $lockTimeoutException) {
            $duplicate = $lockTimeoutException;
        }
    };

    $this->manager->enqueue($this->bot, queued($this->threadId, 'Only once', '1'));
    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBe(['Only once'])
        ->and($duplicate)->toBeInstanceOf(LockTimeoutException::class);
});

it('delays the first turn by the configured debounce', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->enqueue($this->bot->debounce(2), queued($this->threadId, 'First', '1'));

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->delay === 2);
});

it('keeps the schedule alive for the length of a bot debounce', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->enqueue($this->bot->debounce(600), queued($this->threadId, 'First', '1'));

    $this->travel(200)->seconds();

    expect(app(ThreadCoordinator::class)->scheduled('demo', $this->threadId))->toBeTrue();

    $this->travel(600)->seconds();

    expect(app(ThreadCoordinator::class)->scheduled('demo', $this->threadId))->toBeFalse();
});

it('bounds the queued turn with the configured timeout', function (): void {
    config()->set('converse.processing.timeout', 120);

    expect(new ProcessPendingMessages('demo', $this->threadId)->timeout)->toBe(120);
});

it('schedules again after a queued turn fails', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->enqueue($this->bot, queued($this->threadId, 'First', '1'));
    new ProcessPendingMessages('demo', $this->threadId)->failed(null);
    $this->manager->enqueue($this->bot, queued($this->threadId, 'Second', '2'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 2);

    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBe(['Second'])
        ->and($this->skipped[0])->toBe(['First']);
});

it('releases the schedule when the job cannot be dispatched', function (): void {
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    expect(fn () => app(ConcurrencyManager::class)->enqueue($this->bot, queued($this->threadId, 'First', '1')))
        ->toThrow(RuntimeException::class, 'queue unavailable')
        ->and(app(ThreadCoordinator::class)->scheduled('demo', $this->threadId))->toBeFalse();
});

it('answers the newest message of a burst and carries the rest', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    foreach (range(1, 7) as $number) {
        $this->manager->dispatch($this->bot, queued($this->threadId, (string) $number, (string) $number));
    }

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);

    turn('demo', $this->threadId);

    expect($this->handled)->toBe(['7'])
        ->and($this->skipped[0])->toBe(['1', '2', '3', '4', '5', '6'])
        ->and(MessageModel::query()->where('status', MessageStatus::Processed)->count())->toBe(7);
});

it('drains messages that arrive after a turn ends', function (): void {
    $this->manager->dispatch($this->bot, queued($this->threadId, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->threadId, 'Second', '2'));

    expect($this->handled)->toBe(['First', 'Second']);
});

it('waits for a burst to finish landing before opening the turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->threadId, '1', '1'));
    $this->manager->dispatch($this->bot, queued($this->threadId, '2', '2'));

    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->settled === 1 && $job->delay === ConcurrencyManager::SETTLE_SECONDS);

    foreach (['3', '4', '5', '6', '7'] as $text) {
        $this->manager->dispatch($this->bot, queued($this->threadId, $text, $text));
    }

    new ProcessPendingMessages('demo', $this->threadId, 1)->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    new ProcessPendingMessages('demo', $this->threadId, 2)->handle($this->manager);

    expect($this->handled)->toBe(['7'])
        ->and($this->skipped[0])->toBe(['1', '2', '3', '4', '5', '6']);
});

it('waits for a burst on a cache store that hands numerics back as strings', function (): void {
    $store = new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    };

    Cache::extend('numeric-string', fn (): Repository => Cache::repository($store));
    config()->set('cache.stores.numeric-string', ['driver' => 'numeric-string']);
    config()->set('converse.cache.store', 'numeric-string');

    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->threadId, '1', '1'));
    $this->manager->dispatch($this->bot, queued($this->threadId, '2', '2'));

    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->settled === 1);
});

it('opens the turn at once for a message nothing follows', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->threadId, 'Only one', '1'));

    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBe(['Only one']);

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);
});

it('opens the turn at once when the same message is delivered twice', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->threadId, 'Only one', '1'));
    $this->manager->dispatch($this->bot, queued($this->threadId, 'Only one', '1'));

    new ProcessPendingMessages('demo', $this->threadId)->handle($this->manager);

    expect($this->handled)->toBe(['Only one'])
        ->and(MessageModel::query()->count())->toBe(1);

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);
});

it('stops waiting once a thread nobody stops typing on hits the settle limit', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->threadId, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->threadId, 'Second', '2'));

    new ProcessPendingMessages('demo', $this->threadId, ConcurrencyManager::SETTLE_LIMIT)->handle($this->manager);

    expect($this->handled)->toBe(['Second']);
});
