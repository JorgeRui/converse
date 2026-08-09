<?php

declare(strict_types=1);

use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\ThreadId;

beforeEach(function (): void {
    $this->store = app(ThreadStore::class);
    $this->threadId = new ThreadId('telegram', 'C1', 'T1');
});

it('tracks thread subscriptions', function (): void {
    expect($this->store->isSubscribed($this->threadId))->toBeFalse();

    $this->store->subscribe($this->threadId);

    expect($this->store->isSubscribed($this->threadId))->toBeTrue();

    $this->store->unsubscribe($this->threadId);

    expect($this->store->isSubscribed($this->threadId))->toBeFalse();
});

it('stores arbitrary thread state', function (): void {
    $this->store->putState($this->threadId, 'step', 'awaiting-approval');
    $this->store->putState($this->threadId, 'order', 1042);

    expect($this->store->state($this->threadId))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $this->store->forgetState($this->threadId, 'step');

    expect($this->store->state($this->threadId))->toBe(['order' => 1042]);
});

it('records processed events per driver and event id', function (): void {
    $this->store->markProcessed('telegram', 'e1');

    expect($this->store->wasProcessed('telegram', 'e1'))->toBeTrue()
        ->and($this->store->wasProcessed('slack', 'e1'))->toBeFalse();
});

it('provides a per-thread lock for serialized work', function (): void {
    $lock = $this->store->lock($this->threadId);

    expect($lock->get())->toBeTrue()
        ->and($this->store->lock($this->threadId)->get())->toBeFalse();

    $lock->release();

    expect($this->store->lock($this->threadId)->get())->toBeTrue();
});

it('binds approval continuations and consumes them once', function (): void {
    $this->store->putApproval('secret', [
        'bot' => 'support',
        'threadId' => $this->threadId->encode(),
        'author' => 'U1',
        'conversation_id' => 'conversation-one',
    ]);

    expect($this->store->consumeApproval('secret', 'support', $this->threadId, 'U2'))->toBeNull()
        ->and($this->store->consumeApproval('secret', 'support', $this->threadId, 'U1'))
        ->toMatchArray(['conversation_id' => 'conversation-one'])
        ->and($this->store->consumeApproval('secret', 'support', $this->threadId, 'U1'))->toBeNull();
});

it('caps cache-backed history at the retention limit', function (): void {
    foreach (range(1, ThreadStore::HISTORY_LIMIT + 5) as $i) {
        $this->store->pushHistory($this->threadId, ['id' => (string) $i]);
    }

    $history = $this->store->history($this->threadId);

    expect($history)->toHaveCount(ThreadStore::HISTORY_LIMIT)
        ->and($history[0]['id'])->toBe('6');
});

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $this->store->subscribe($this->threadId);

    expect(cache()->store('dedicated')->get("converse:sub:{$this->threadId}"))->toBeTrue()
        ->and(cache()->store('array')->get("converse:sub:{$this->threadId}"))->toBeNull();
});
