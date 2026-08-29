<?php

declare(strict_types=1);

use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('records processed events per driver and event id', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue()
        ->and($coordination->wasProcessed('slack', 'e1', 'support'))->toBeFalse();
});

it('keeps processed events for the configured dedupe window', function (): void {
    config()->set('converse.processing.dedupe_ttl', 3600);

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed('telegram', 'e1', 'support');

    $this->travel(1200)->seconds();

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue();

    $this->travel(3600)->seconds();

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeFalse();
});

it('isolates processed events between bots', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue()
        ->and($coordination->wasProcessed('telegram', 'e1', 'sales'))->toBeFalse();
});

it('provides a per-bot thread lock for serialized work', function (): void {
    $coordination = app(ThreadCoordinator::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $lock = $coordination->lock('support', $threadId);

    expect($lock->get())->toBeTrue()
        ->and($coordination->lock('support', $threadId)->get())->toBeFalse()
        ->and($coordination->lock('sales', $threadId)->get())->toBeTrue();

    $lock->release();

    expect($coordination->lock('support', $threadId)->get())->toBeTrue();
});

it('binds approval continuations and consumes them once', function (): void {
    $coordination = app(ThreadCoordinator::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $continuation = new ApprovalContinuation(
        'support',
        $threadId->encode(),
        'U1',
        new Message($threadId, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        ['approval-one'],
        new SentMessage($threadId, 'M1'),
    );
    $coordination->putApproval('secret', $continuation);

    expect($coordination->consumeApproval('secret', 'support', $threadId, 'U2'))->toBeNull()
        ->and($coordination->consumeApproval('secret', 'support', $threadId, 'U1'))->toEqual($continuation)
        ->and($coordination->consumeApproval('secret', 'support', $threadId, 'U1'))->toBeNull();
});

it('coordinates threads when processing values arrive from the environment as strings', function (): void {
    config()->set('converse.processing', [
        'debounce' => '2',
        'timeout' => '120',
        'lock_ttl' => '90',
        'lock_wait' => '60',
        'approval_ttl' => '3600',
    ]);

    $coordination = app(ThreadCoordinator::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $continuation = new ApprovalContinuation(
        'support',
        $threadId->encode(),
        'U1',
        new Message($threadId, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        ['approval-one'],
        new SentMessage($threadId, 'M1'),
    );

    $coordination->lock('support', $threadId)->get();
    $coordination->putApproval('secret', $continuation);

    expect($coordination->consumeApproval('secret', 'support', $threadId, 'U1'))->toEqual($continuation);
});

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue();

    config()->set('converse.cache.store', 'array');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeFalse();
});

it('counts arrivals on a cache store that returns numerics as strings', function (): void {
    config()->set('converse.cache.store', 'redis');
    config()->set('database.redis.cache.database', 14);

    try {
        cache()->store('redis')->clear();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is unavailable.');
    }

    $coordination = app(ThreadCoordinator::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $coordination->markArrival('demo', $threadId);
    $coordination->markScheduled('demo', $threadId, 0);

    expect($coordination->scheduled('demo', $threadId))->toBeTrue()
        ->and($coordination->arrivals('demo', $threadId))->toBe(1)
        ->and($coordination->scheduledArrivals('demo', $threadId))->toBe(1);

    $coordination->markArrival('demo', $threadId);

    expect($coordination->arrivals('demo', $threadId))->toBe(2)
        ->and($coordination->scheduledArrivals('demo', $threadId))->toBe(1);
});
