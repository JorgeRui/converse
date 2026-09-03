<?php

declare(strict_types=1);

use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('tracks thread subscriptions', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->isSubscribed($thread))->toBeFalse();

    $store->subscribe($thread);

    expect($store->isSubscribed($thread))->toBeTrue();

    $store->unsubscribe($thread);

    expect($store->isSubscribed($thread))->toBeFalse();
});

it('isolates thread subscriptions between bots', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->subscribe($thread, 'support');

    expect($store->isSubscribed($thread, 'support'))->toBeTrue()
        ->and($store->isSubscribed($thread, 'sales'))->toBeFalse();
});

it('reads legacy thread subscriptions for bot-scoped threads', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->subscribe($thread);

    expect($store->isSubscribed($thread, 'support'))->toBeTrue();

    $store->unsubscribe($thread, 'support');

    expect($store->isSubscribed($thread, 'support'))->toBeFalse();
});

it('stores arbitrary thread meta', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'step', 'awaiting-approval');
    $store->putMeta($thread, 'order', 1042);

    expect($store->meta($thread))->toBe(['step' => 'awaiting-approval', 'order' => 1042]);

    $store->forgetMeta($thread, 'step');

    expect($store->meta($thread))->toBe(['order' => 1042]);
});

it('isolates arbitrary thread meta between bots', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->putMeta($thread, 'step', 'selling', 'sales');

    expect($store->meta($thread, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread, 'sales'))->toBe(['step' => 'selling'])
        ->and($store->meta($thread))->toBeEmpty();
});

it('stores one agent conversation per bot-bound thread', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($store->agentConversation('support', $thread))->toBeNull();

    $store->putAgentConversation('support', $thread, 'conversation-one');
    $store->putAgentConversation('sales', $thread, 'conversation-two');

    expect($store->agentConversation('support', $thread))->toBe('conversation-one')
        ->and($store->agentConversation('sales', $thread))->toBe('conversation-two');
});

it('copies legacy meta on the first bot-scoped write', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $store->putMeta($thread, 'legacy', true);

    expect($store->meta($thread, 'support'))->toBe(['legacy' => true]);

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->forgetMeta($thread, 'legacy', 'support');

    expect($store->meta($thread, 'support'))->toBe(['step' => 'supporting'])
        ->and($store->meta($thread))->toBe(['legacy' => true])
        ->and($store->meta($thread, 'sales'))->toBe(['legacy' => true]);
});

it('serializes thread meta mutations with a bot-scoped lock', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    $coordination = Mockery::mock(ThreadCoordinator::class, [app('cache')])->makePartial();

    $coordination->shouldReceive('withMetaLock')
        ->twice()
        ->with($thread, 'support', Mockery::type(Closure::class))
        ->andReturnUsing(fn (Thread $thread, ?string $bot, Closure $callback): mixed => $callback());

    $store = new DatabaseConversationStore($coordination);

    $store->putMeta($thread, 'step', 'supporting', 'support');
    $store->forgetMeta($thread, 'step', 'support');

    expect($store->meta($thread, 'support'))->toBeEmpty();
});

it('keeps an unavailable attachment apart from the staged ones across a redelivery', function (): void {
    $store = app(ConversationStore::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $message = new Message($thread, 'did you saw the audio?', new User('U1'), new DateTimeImmutable, id: 'M1');

    $message->withAttachments(
        [new Attachment(AttachmentType::Document, mimeType: 'text/plain', name: 'notes.txt', disk: Attachment::defaultDisk(), path: 'converse/attachments/notes.txt')],
        [new Attachment(AttachmentType::Audio, mimeType: 'audio/ogg', name: 'voice.ogg', unavailable: 'this bot cannot read audio files')],
    );

    $store->appendUserMessage('demo', $message);

    [$pending] = $store->pendingMessages('demo', $thread);

    expect($pending->attachments())->toHaveCount(1)
        ->and($pending->attachments()[0]->name())->toBe('notes.txt')
        ->and($pending->unavailable())->toHaveCount(1)
        ->and($pending->unavailable()[0]->unavailable())->toBe('this bot cannot read audio files')
        ->and($pending->toContext())->toContain('unavailable="this bot cannot read audio files"');
});
