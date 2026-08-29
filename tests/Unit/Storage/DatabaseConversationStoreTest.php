<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('tracks thread subscriptions', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    expect($store->isSubscribed($threadId))->toBeFalse();

    $store->subscribe($threadId);

    expect($store->isSubscribed($threadId))->toBeTrue();

    $store->unsubscribe($threadId);

    expect($store->isSubscribed($threadId))->toBeFalse();
});

it('isolates thread subscriptions between bots', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $store->subscribe($threadId, 'support');

    expect($store->isSubscribed($threadId, 'support'))->toBeTrue()
        ->and($store->isSubscribed($threadId, 'sales'))->toBeFalse();
});

it('reads legacy thread subscriptions for bot-scoped threads', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $store->subscribe($threadId);

    expect($store->isSubscribed($threadId, 'support'))->toBeTrue();

    $store->unsubscribe($threadId, 'support');

    expect($store->isSubscribed($threadId, 'support'))->toBeFalse();
});

it('stores arbitrary thread meta', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $store->putMeta($threadId, 'step', 'awaiting-approval');
    $store->putMeta($threadId, 'order', 1042);

    expect($store->meta($threadId))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $store->forgetMeta($threadId, 'step');

    expect($store->meta($threadId))->toBe(['order' => 1042]);
});

it('isolates arbitrary thread meta between bots', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $store->putMeta($threadId, 'step', 'supporting', 'support');
    $store->putMeta($threadId, 'step', 'selling', 'sales');

    expect($store->meta($threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($threadId, 'sales'))->toBe(['step' => 'selling'])
        ->and($store->meta($threadId))->toBeEmpty();
});

it('stores one agent conversation per bot-bound thread', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    expect($store->agentConversation('support', $threadId))->toBeNull();

    $store->putAgentConversation('support', $threadId, 'conversation-one');
    $store->putAgentConversation('sales', $threadId, 'conversation-two');

    expect($store->agentConversation('support', $threadId))->toBe('conversation-one')
        ->and($store->agentConversation('sales', $threadId))->toBe('conversation-two');
});

it('copies legacy meta on the first bot-scoped write', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $store->putMeta($threadId, 'legacy', true);

    expect($store->meta($threadId, 'support'))->toBe(['legacy' => true]);

    $store->putMeta($threadId, 'step', 'supporting', 'support');
    $store->forgetMeta($threadId, 'legacy', 'support');

    expect($store->meta($threadId, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($threadId))->toBe(['legacy' => true])
        ->and($store->meta($threadId, 'sales'))->toBe(['legacy' => true]);
});

it('serializes thread meta mutations with a bot-scoped lock', function (): void {
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')])->makePartial();

    $coordination->shouldReceive('withMetaLock')
        ->twice()
        ->with($threadId, 'support', Mockery::type(Closure::class))
        ->andReturnUsing(fn (ThreadId $threadId, ?string $bot, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination);

    $store->putMeta($threadId, 'step', 'supporting', 'support');
    $store->forgetMeta($threadId, 'step', 'support');

    expect($store->meta($threadId, 'support'))->toBeEmpty();
});

it('keeps an unavailable attachment apart from the staged ones across a redelivery', function (): void {
    $store = app(ConversationStore::class);
    $threadId = new ThreadId('telegram', 'C1', 'T1');

    $message = new Message($threadId, 'did you saw the audio?', new User('U1'), new DateTimeImmutable, id: 'M1');

    $message->withAttachments(
        [new Attachment(AttachmentType::Document, mimeType: 'text/plain', name: 'notes.txt', disk: Attachment::disk(), path: 'converse/attachments/notes.txt')],
        [new Attachment(AttachmentType::Audio, mimeType: 'audio/ogg', name: 'voice.ogg', unavailable: 'this bot cannot read audio files')],
    );

    $store->appendUserMessage('demo', $message);

    [$pending] = $store->pendingMessages('demo', $threadId);

    expect($pending->attachments)->toHaveCount(1)
        ->and($pending->attachments[0]->name)->toBe('notes.txt')
        ->and($pending->unavailable)->toHaveCount(1)
        ->and($pending->unavailable[0]->unavailable)->toBe('this bot cannot read audio files')
        ->and($pending->toContext())->toContain('unavailable="this bot cannot read audio files"');
});
