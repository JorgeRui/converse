<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ApprovalStore;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseApprovalStore;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->approvals = app(ApprovalStore::class);
    $this->thread = new Thread('telegram', 'C1', 'T1');
});

function pausedTurn(Thread $thread, ?string $user = 'U1', bool $directMessage = false): ApprovalContinuation
{
    return new ApprovalContinuation(
        'support',
        $thread->encode(),
        $user,
        new Message($thread, 'Hello', new User('U1'), new DateTimeImmutable, isDirectMessage: $directMessage),
        'conversation-one',
        collect(['approval-one']),
        new SentMessage($thread, 'M1'),
    );
}

it('hands the paused turn to the user deciding it, once', function (): void {
    $continuation = pausedTurn($this->thread);

    $this->approvals->put('secret', $continuation, 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('support'), 'U2'))->toBeNull()
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toEqual($continuation)
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull();
});

it('refuses a decision from another bot or thread', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('other'), 'U1'))->toBeNull()
        ->and($this->approvals->consume('secret', new Thread('telegram', 'C2', 'T1', bot: 'support'), 'U1'))->toBeNull()
        ->and($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('secret');
});

it('lets anyone decide an approval a schedule requested', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread, user: null), 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('support'), 'U9'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('keeps the paused turn encrypted at rest', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    $column = json_decode(ThreadModel::query()->sole()->getRawOriginal('pending_approvals'), true);

    expect($column['secret']['continuation'])->not->toContain('Hello');
});

it('survives the cache being cleared', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    Cache::flush();

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('secret')
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('knows which approval a thread is waiting on until it expires', function (): void {
    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull();

    $this->approvals->put('older', pausedTurn($this->thread), 3600);
    $this->travel(1)->second();
    $this->approvals->put('newer', pausedTurn($this->thread), 60);

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('newer');

    $this->travel(61)->seconds();

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull();
});

it('lets a text reply decide only the newest approval while older buttons keep working', function (): void {
    $this->approvals->put('older', pausedTurn($this->thread), 3600);
    $this->approvals->put('newer', pausedTurn($this->thread), 3600);

    $this->approvals->consume('newer', $this->thread->withBot('support'), 'U1');

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull()
        ->and($this->approvals->consume('older', $this->thread->withBot('support'), 'U1'))->toBeInstanceOf(ApprovalContinuation::class);
});

it('waits on a restored approval again', function (): void {
    $this->approvals->put('older', pausedTurn($this->thread), 3600);
    $this->approvals->put('newer', pausedTurn($this->thread), 3600);
    $this->approvals->put('older', pausedTurn($this->thread), 3600);

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBe('older');
});

it('drops expired approvals on the next request', function (): void {
    $this->approvals->put('expired', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();
    $this->approvals->put('fresh', pausedTurn($this->thread), 3600);

    expect(ThreadModel::query()->sole()->pending_approvals->keys()->all())->toBe(['fresh']);
});

it('drops expired approvals when a decision arrives too late', function (): void {
    $this->approvals->put('expired', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();

    expect($this->approvals->consume('expired', $this->thread->withBot('support'), 'U1'))->toBeNull()
        ->and(ThreadModel::query()->sole()->pending_approvals)->toBeNull();
});

it('keeps the approvals that have not expired when a decision arrives too late', function (): void {
    $this->approvals->put('expired', pausedTurn($this->thread), 60);
    $this->approvals->put('fresh', pausedTurn($this->thread), 3600);
    $this->approvals->put('newest', pausedTurn($this->thread), 60);

    $this->travel(61)->seconds();
    $this->approvals->consume('expired', $this->thread->withBot('support'), 'U1');

    $pending = ThreadModel::query()->sole()->pending_approvals;

    expect($pending->keys()->all())->toBe(['fresh'])
        ->and($pending->get('fresh')->isAwaitingReply())->toBeFalse();
});

it('leaves the pending approvals alone when a refused decision finds nothing expired', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    expect($this->approvals->consume('secret', $this->thread->withBot('support'), 'U9'))->toBeNull()
        ->and(ThreadModel::query()->sole()->pending_approvals->get('secret')->isAwaitingReply())->toBeTrue();
});

it('clears the pending approvals once the last one is decided', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);
    $this->approvals->consume('secret', $this->thread->withBot('support'), 'U1');

    expect(ThreadModel::query()->sole()->getRawOriginal('pending_approvals'))->toBeNull();
});

it('stores approvals on the existing thread row', function (): void {
    app(ConversationStore::class)->putAgentConversation($this->thread->withBot('support'), 'conversation-one');

    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    expect(ThreadModel::query()->sole())
        ->agent_conversation_id->toBe('conversation-one')
        ->pending_approvals->not->toBeNull();
});

it('creates a direct message thread row for a direct message approval', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread, directMessage: true), 3600);

    expect(ThreadModel::query()->sole()->type)->toBe(ThreadType::DirectMessage);
});

it('forgets approvals when their thread is deleted', function (): void {
    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    ThreadModel::query()->sole()->delete();

    expect($this->approvals->pendingFor($this->thread->withBot('support')))->toBeNull()
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull();
});

it('fails loudly when an approval holds no continuation', function (): void {
    ThreadModel::query()->create([
        'bot' => 'support',
        'connection' => 'telegram',
        'external_id' => $this->thread->externalId(),
        'pending_approvals' => [
            'broken' => ['continuation' => Crypt::encrypt('nope'), 'user' => null, 'expires_at' => now()->addHour()->getTimestamp(), 'awaiting_reply' => true],
        ],
    ]);

    $this->approvals->consume('broken', $this->thread->withBot('support'), 'U1');
})->throws(ShouldNotHappenException::class, 'Approval [broken] holds no continuation.');

it('hands the paused turn to nobody when another decision took it first', function (): void {
    $store = new class extends DatabaseApprovalStore
    {
        protected function lockedThreadRow(Thread $thread): ?ThreadModel
        {
            (new DatabaseApprovalStore)->consume('secret', $thread, 'U1');

            return parent::lockedThreadRow($thread);
        }
    };

    $this->approvals->put('secret', pausedTurn($this->thread), 3600);

    expect($store->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull()
        ->and($this->approvals->consume('secret', $this->thread->withBot('support'), 'U1'))->toBeNull();
});
