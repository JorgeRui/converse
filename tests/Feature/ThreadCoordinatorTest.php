<?php

declare(strict_types=1);

use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Author;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\ThreadId;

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

it('stores arbitrary thread state', function (): void {
    $this->store->putState($this->threadId, 'step', 'awaiting-approval');
    $this->store->putState($this->threadId, 'order', 1042);

    expect($this->store->state($this->threadId))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $this->store->forgetState($this->threadId, 'step');

    expect($this->store->state($this->threadId))->toBe(['order' => 1042]);
});

it('isolates arbitrary thread state between bots', function (): void {
    $this->store->putState($this->threadId, 'step', 'supporting', 'support');
    $this->store->putState($this->threadId, 'step', 'selling', 'sales');

    expect($this->store->state($this->threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($this->store->state($this->threadId, 'sales'))->toBe(['step' => 'selling'])
        ->and($this->store->state($this->threadId))->toBeEmpty();
});

it('copies legacy state on the first bot-scoped write', function (): void {
    $this->store->putState($this->threadId, 'legacy', true);

    expect($this->store->state($this->threadId, 'support'))->toBe(['legacy' => true]);

    $this->store->putState($this->threadId, 'step', 'supporting', 'support');
    $this->store->forgetState($this->threadId, 'legacy', 'support');

    expect($this->store->state($this->threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($this->store->state($this->threadId))->toBe(['legacy' => true])
        ->and($this->store->state($this->threadId, 'sales'))->toBe(['legacy' => true]);
});

it('serializes thread state mutations with a bot-scoped lock', function (): void {
    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')])->makePartial();

    $coordination->shouldReceive('withStateLock')
        ->twice()
        ->with($this->threadId, 'support', Mockery::type(Closure::class))
        ->andReturnUsing(fn (ThreadId $threadId, ?string $bot, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination, app(BotRegistrar::class), app('filesystem'));

    $store->putState($this->threadId, 'step', 'supporting', 'support');
    $store->forgetState($this->threadId, 'step', 'support');

    expect($store->state($this->threadId, 'support'))->toBeEmpty();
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

it('provides a per-thread lock for serialized work', function (): void {
    $lock = $this->coordination->lock($this->threadId);

    expect($lock->get())->toBeTrue()
        ->and($this->coordination->lock($this->threadId)->get())->toBeFalse();

    $lock->release();

    expect($this->coordination->lock($this->threadId)->get())->toBeTrue();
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

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $this->coordination->markProcessed('telegram', 'e1');

    expect(cache()->store('dedicated')->has('converse:dedupe:telegram:e1'))->toBeTrue()
        ->and(cache()->store('array')->has('converse:dedupe:telegram:e1'))->toBeFalse();
});
