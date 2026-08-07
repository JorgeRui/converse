<?php

declare(strict_types=1);

use Laravel\Converse\ConversationKey;
use Laravel\Converse\State\ConversationStore;

beforeEach(function () {
    $this->store = app(ConversationStore::class);
    $this->key = new ConversationKey('telegram', 'C1', 'T1');
});

it('tracks conversation subscriptions', function () {
    expect($this->store->isSubscribed($this->key))->toBeFalse();

    $this->store->subscribe($this->key);

    expect($this->store->isSubscribed($this->key))->toBeTrue();

    $this->store->unsubscribe($this->key);

    expect($this->store->isSubscribed($this->key))->toBeFalse();
});

it('stores arbitrary conversation state', function () {
    $this->store->putState($this->key, 'step', 'awaiting-approval');
    $this->store->putState($this->key, 'order', 1042);

    expect($this->store->state($this->key))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $this->store->forgetState($this->key, 'step');

    expect($this->store->state($this->key))->toBe(['order' => 1042]);
});

it('deduplicates events by driver and event id', function () {
    expect($this->store->dedupe('telegram', 'e1'))->toBeTrue()
        ->and($this->store->dedupe('telegram', 'e1'))->toBeFalse()
        ->and($this->store->dedupe('slack', 'e1'))->toBeTrue();
});

it('provides a per-conversation lock for serialized work', function () {
    $lock = $this->store->lock($this->key);

    expect($lock->get())->toBeTrue()
        ->and($this->store->lock($this->key)->get())->toBeFalse();

    $lock->release();

    expect($this->store->lock($this->key)->get())->toBeTrue();
});

it('binds approval continuations and consumes them once', function () {
    $this->store->putApproval('secret', [
        'bot' => 'support',
        'key' => $this->key->encode(),
        'author' => 'U1',
        'conversation_id' => 'conversation-one',
    ]);

    expect($this->store->consumeApproval('secret', 'support', $this->key, 'U2'))->toBeNull()
        ->and($this->store->consumeApproval('secret', 'support', $this->key, 'U1'))
        ->toMatchArray(['conversation_id' => 'conversation-one'])
        ->and($this->store->consumeApproval('secret', 'support', $this->key, 'U1'))->toBeNull();
});

it('caps cache-backed history at the retention limit', function () {
    foreach (range(1, ConversationStore::HISTORY_LIMIT + 5) as $i) {
        $this->store->pushHistory($this->key, ['id' => (string) $i]);
    }

    $history = $this->store->history($this->key);

    expect($history)->toHaveCount(ConversationStore::HISTORY_LIMIT)
        ->and($history[0]['id'])->toBe('6');
});

it('uses the configured cache store', function () {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $this->store->subscribe($this->key);

    expect(cache()->store('dedicated')->get("converse:sub:{$this->key}"))->toBeTrue()
        ->and(cache()->store('array')->get("converse:sub:{$this->key}"))->toBeNull();
});
