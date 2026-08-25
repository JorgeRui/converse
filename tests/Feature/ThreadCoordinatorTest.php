<?php

declare(strict_types=1);

use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    $this->store = app(ConversationStore::class);
    $this->coordination = app(ThreadCoordinator::class);
    $this->threadId = new ThreadId('telegram', 'C1', 'T1');
});

it('tracks thread subscriptions', function (): void {
    expect($this->store->isSubscribed($this->threadId))->toBeFalse();

    $this->store->subscribe($this->threadId);

    expect($this->store->isSubscribed($this->threadId))->toBeTrue();

    $this->store->unsubscribe($this->threadId);

    expect($this->store->isSubscribed($this->threadId))->toBeFalse();
});

it('isolates thread subscriptions between bots', function (): void {
    $this->store->subscribe($this->threadId, 'support');

    expect($this->store->isSubscribed($this->threadId, 'support'))->toBeTrue()
        ->and($this->store->isSubscribed($this->threadId, 'sales'))->toBeFalse();
});

it('reads legacy thread subscriptions for bot-scoped threads', function (): void {
    $this->store->subscribe($this->threadId);

    expect($this->store->isSubscribed($this->threadId, 'support'))->toBeTrue();

    $this->store->unsubscribe($this->threadId, 'support');

    expect($this->store->isSubscribed($this->threadId, 'support'))->toBeFalse();
});

it('stores arbitrary thread meta', function (): void {
    $this->store->putMeta($this->threadId, 'step', 'awaiting-approval');
    $this->store->putMeta($this->threadId, 'order', 1042);

    expect($this->store->meta($this->threadId))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $this->store->forgetMeta($this->threadId, 'step');

    expect($this->store->meta($this->threadId))->toBe(['order' => 1042]);
});

it('isolates arbitrary thread meta between bots', function (): void {
    $this->store->putMeta($this->threadId, 'step', 'supporting', 'support');
    $this->store->putMeta($this->threadId, 'step', 'selling', 'sales');

    expect($this->store->meta($this->threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($this->store->meta($this->threadId, 'sales'))->toBe(['step' => 'selling'])
        ->and($this->store->meta($this->threadId))->toBeEmpty();
});

it('stores one agent conversation per bot-bound thread', function (): void {
    expect($this->store->agentConversation('support', $this->threadId))->toBeNull();

    $this->store->putAgentConversation('support', $this->threadId, 'conversation-one');
    $this->store->putAgentConversation('sales', $this->threadId, 'conversation-two');

    expect($this->store->agentConversation('support', $this->threadId))->toBe('conversation-one')
        ->and($this->store->agentConversation('sales', $this->threadId))->toBe('conversation-two');
});

it('copies legacy meta on the first bot-scoped write', function (): void {
    $this->store->putMeta($this->threadId, 'legacy', true);

    expect($this->store->meta($this->threadId, 'support'))->toBe(['legacy' => true]);

    $this->store->putMeta($this->threadId, 'step', 'supporting', 'support');
    $this->store->forgetMeta($this->threadId, 'legacy', 'support');

    expect($this->store->meta($this->threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($this->store->meta($this->threadId))->toBe(['legacy' => true])
        ->and($this->store->meta($this->threadId, 'sales'))->toBe(['legacy' => true]);
});

it('serializes thread meta mutations with a bot-scoped lock', function (): void {
    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')])->makePartial();

    $coordination->shouldReceive('withMetaLock')
        ->twice()
        ->with($this->threadId, 'support', Mockery::type(Closure::class))
        ->andReturnUsing(fn (ThreadId $threadId, ?string $bot, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination);

    $store->putMeta($this->threadId, 'step', 'supporting', 'support');
    $store->forgetMeta($this->threadId, 'step', 'support');

    expect($store->meta($this->threadId, 'support'))->toBeEmpty();
});

it('records processed events per driver and event id', function (): void {
    $this->coordination->markProcessed('telegram', 'e1');

    expect($this->coordination->wasProcessed('telegram', 'e1'))->toBeTrue()
        ->and($this->coordination->wasProcessed('slack', 'e1'))->toBeFalse();
});

it('isolates processed events between bots', function (): void {
    $this->coordination->markProcessed('telegram', 'e1', 'support');

    expect($this->coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue()
        ->and($this->coordination->wasProcessed('telegram', 'e1', 'sales'))->toBeFalse();
});

it('never moves a listener offset backwards', function (): void {
    $this->coordination->advanceListenerOffset('telegram', 100);
    $this->coordination->advanceListenerOffset('telegram', 90);

    expect($this->coordination->listenerOffset('telegram'))->toBe(100);
});

it('provides a per-bot thread lock for serialized work', function (): void {
    $lock = $this->coordination->lock('support', $this->threadId);

    expect($lock->get())->toBeTrue()
        ->and($this->coordination->lock('support', $this->threadId)->get())->toBeFalse()
        ->and($this->coordination->lock('sales', $this->threadId)->get())->toBeTrue();

    $lock->release();

    expect($this->coordination->lock('support', $this->threadId)->get())->toBeTrue();
});

it('binds approval continuations and consumes them once', function (): void {
    $continuation = new ApprovalContinuation(
        'support',
        $this->threadId->encode(),
        'U1',
        new Message($this->threadId, 'Hello', new Author('U1')),
        'conversation-one',
        ['approval-one'],
        new SentMessage($this->threadId, 'M1'),
    );
    $this->coordination->putApproval('secret', $continuation);

    expect($this->coordination->consumeApproval('secret', 'support', $this->threadId, 'U2'))->toBeNull()
        ->and($this->coordination->consumeApproval('secret', 'support', $this->threadId, 'U1'))->toEqual($continuation)
        ->and($this->coordination->consumeApproval('secret', 'support', $this->threadId, 'U1'))->toBeNull();
});

it('accepts cached approval continuations created before participants were stored', function (): void {
    $continuation = new ReflectionClass(ApprovalContinuation::class)->newInstanceWithoutConstructor();

    expect($continuation->participant())->toBeNull();
});

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $this->coordination->markProcessed('telegram', 'e1');

    expect(cache()->store('dedicated')->has('laravel_converse:dedupe:telegram:e1'))->toBeTrue()
        ->and(cache()->store('array')->has('laravel_converse:dedupe:telegram:e1'))->toBeFalse();
});

it('counts arrivals on a cache store that returns numerics as strings', function (): void {
    config()->set('converse.cache.store', 'redis');
    config()->set('database.redis.cache.database', 14);

    try {
        cache()->store('redis')->clear();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is unavailable.');
    }

    $this->coordination->markArrival('demo', $this->threadId);
    $this->coordination->markScheduled('demo', $this->threadId);

    expect($this->coordination->scheduled('demo', $this->threadId))->toBeTrue()
        ->and($this->coordination->arrivals('demo', $this->threadId))->toBe(1)
        ->and($this->coordination->scheduledArrivals('demo', $this->threadId))->toBe(1);

    $this->coordination->markArrival('demo', $this->threadId);

    expect($this->coordination->arrivals('demo', $this->threadId))->toBe(2)
        ->and($this->coordination->scheduledArrivals('demo', $this->threadId))->toBe(1);
});
