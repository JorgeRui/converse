<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

beforeEach(function (): void {
    $this->fake = Converse::fake();
    $this->handled = [];
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');

    $this->threadId = new ThreadId('fake', 'C1', 'T1');
    $this->user = new User('U1', name: 'Uma');
});

afterEach(function (): void {
    ConverseManager::$threadModel = ThreadModel::class;
    ConverseManager::$messageModel = MessageModel::class;
});

it('persists inbound messages without their raw payload', function (): void {
    $store = app(ConversationStore::class);

    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', meta: ['raw' => ['update' => 1], 'locale' => 'en']));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello'])
        ->and($row->getAttribute('role'))->toBe('user')
        ->and($row->getAttribute('external_id'))->toBe('10')
        ->and($row->getAttribute('text'))->toBe('Hello')
        ->and($row->getAttribute('external_user')['id'])->toBe('U1')
        ->and($row->getAttribute('meta'))->toBe(['locale' => 'en'])
        ->and($store->messages($this->threadId, 'demo')->first()?->meta)->toBe(['locale' => 'en'])
        ->and($row->status)->toBe(MessageStatus::Processed)
        ->and($row->thread->getAttribute('bot'))->toBe('demo')
        ->and($row->thread->getAttribute('updated_at'))->not->toBeNull();
});

it('ignores replayed messages even after the cache is flushed', function (): void {
    $message = fn (): Message => new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10');

    Converse::incoming('demo', $message());
    Cache::flush();
    Converse::incoming('demo', $message());

    expect($this->handled)->toBe(['Hello'])
        ->and(MessageModel::query()->count())->toBe(1);
});

it('reprocesses an edited message and resets its row', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1'));
    Converse::incoming('demo', new Message($this->threadId, 'Hello!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello', 'Hello!'])
        ->and($row->getAttribute('text'))->toBe('Hello!')
        ->and($row->getAttribute('external_edited_at'))->not->toBeNull()
        ->and($row->status)->toBe(MessageStatus::Processed);
});

it('processes messages after the cache is flushed away', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'First', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Cache::flush();
    Converse::incoming('demo', new Message($this->threadId, 'Second', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    expect($this->handled)->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('recovers a queued turn after the cache is flushed away', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    Converse::incoming('demo', new Message($this->threadId, 'First', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Cache::flush();
    Converse::incoming('demo', new Message($this->threadId, 'Second', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 2);

    new ProcessPendingMessages('demo', $this->threadId)->handle(app(ConcurrencyManager::class));

    expect($this->handled)->toBe(['Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('leaves a message pending when an edit lands mid-processing', function (): void {
    $store = app(ConversationStore::class);
    $message = new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, id: '10');

    $store->appendUserMessage('demo', $message);
    $store->appendUserMessage('demo', new Message($this->threadId, 'Hello!', $this->user, new DateTimeImmutable, id: '10', editedAt: new DateTimeImmutable));
    $store->completeUserMessage('demo', $message);

    expect(MessageModel::query()->sole()->status)->toBe(MessageStatus::Pending);
});

it('records commands in the transcript', function (): void {
    Converse::incoming('demo', new Command($this->threadId, 'start', $this->user, 'hello', id: 'c1'));

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('/start hello')
        ->and($row->getAttribute('role'))->toBe('user')
        ->and($row->status)->toBe(MessageStatus::Processed);
});

it('applies message updates and deletes to the transcript', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    Converse::incoming('demo', new MessageUpdated(
        new Message($this->threadId, 'Edited', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable),
    ));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Edited');

    Converse::incoming('demo', new MessageDeleted($this->threadId, '10', $this->user, id: 'e3', isDirectMessage: true));

    expect(MessageModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(1);
});

it('records outbound messages', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $thread->send('Hi there');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('role'))->toBe('bot')
        ->and($row->getAttribute('text'))->toBe('Hi there')
        ->and($row->getAttribute('external_user')['is_self'])->toBeTrue()
        ->and($row->status)->toBe(MessageStatus::Processed)
        ->and($row->thread->type)->toBe(ThreadType::Channel);
});

it('classifies inbound direct-message threads', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    expect(MessageModel::query()->sole()->thread->type)->toBe(ThreadType::DirectMessage);
});

it('records a card send using its fallback text', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->send(Card::make('Approval required'));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Approval required');
});

it('records templates by name with their definition', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->sendTemplate('welcome', 'en');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('welcome')
        ->and($row->getAttribute('meta')['template']['language'])->toBe('en')
        ->and($row->getAttribute('meta'))->not->toHaveKey('raw');
});

it('applies outbound edits and deletes to the transcript', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $sent = $thread->send('Hi');
    $thread->edit($sent, 'Bye');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('Bye')
        ->and($row->getAttribute('external_edited_at'))->not->toBeNull();

    $thread->delete($sent);

    expect(MessageModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(1);
});

it('does not fail a delivered send when the transcript write fails', function (): void {
    Exceptions::fake();
    Schema::drop('converse_messages');

    $sent = Converse::bot('demo')->thread('fake', 'C1', 'T1')->send('Hi');

    expect($sent)->toBeInstanceOf(SentMessage::class);
    Exceptions::assertReported(QueryException::class);
});

it('reads thread history from the database on any platform', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($this->threadId, 'Question', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    $thread->send('Answer');

    $newest = collect($thread->messages());

    expect($newest->pluck('text')->all())->toBe(['Answer', 'Question'])
        ->and($newest->last()->user->id)->toBe('U1');
});

it('seeks the database transcript with a cursor instead of scanning it', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    foreach (range(1, 5) as $index) {
        Converse::incoming('demo', new Message($this->threadId, "Message {$index}", $this->user, new DateTimeImmutable, isDirectMessage: true, id: (string) $index));
    }

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(collect($thread->messages(2, '3'))->pluck('text')->all())->toBe(['Message 2', 'Message 1'])
        ->and(collect($thread->messages(2, 'unknown'))->all())->toBeEmpty()
        ->and($queries)->toBeLessThan(12);
});

it('reads channel history across every thread in the channel', function (): void {
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T1'), 'One', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T2'), 'Two', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C9', 'T1'), 'Elsewhere', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '3'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C12', 'T1'), 'Sibling', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '4'));

    $channel = Converse::channelFor(new ChannelId('fake', 'C1'), bot: 'demo');

    expect(collect($channel->messages())->pluck('text')->all())->toBe(['Two', 'One']);
});

it('scopes channel history when the channel id holds like wildcards', function (): void {
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C_1', 'T1'), 'Underscore', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'CX1', 'T1'), 'Decoy', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    $channel = Converse::channelFor(new ChannelId('fake', 'C_1'), bot: 'demo');

    expect(collect($channel->messages())->pluck('text')->all())->toBe(['Underscore']);
});

it('stores a bare channel id for channel-level threads', function (): void {
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T1'), 'Threaded', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Root', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));

    expect(DB::table('converse_threads')->orderBy('id')->pluck('external_id')->all())->toBe(['C1:T1', 'C1']);
});

it('reads channel history across both threaded and channel-level rows', function (): void {
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T1'), 'Threaded', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1'), 'Root', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C12'), 'Sibling', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '3'));

    $channel = Converse::channelFor(new ChannelId('fake', 'C1'), bot: 'demo');

    expect(collect($channel->messages())->pluck('text')->all())->toBe(['Root', 'Threaded']);
});

it('handles a redelivered plain message once', function (): void {
    $message = fn (): Message => new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1');

    Converse::incoming('demo', $message());
    Converse::incoming('demo', $message());

    expect($this->handled)->toBe(['Hello']);
});

it('handles a redelivered edit once but reprocesses a genuine later edit', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e1'));

    $edit = fn (): Message => new Message($this->threadId, 'Hello!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable('2026-01-01T00:00:00Z'));

    Converse::incoming('demo', $edit());
    Converse::incoming('demo', $edit());

    Converse::incoming('demo', new Message($this->threadId, 'Hello!!', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10', eventId: 'e3', editedAt: new DateTimeImmutable('2026-01-01T00:00:00Z')));

    expect($this->handled)->toBe(['Hello', 'Hello!', 'Hello!!']);
});

it('restores direct message mentions from the transcript without losing either flag', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'hey @bot', $this->user, new DateTimeImmutable, isMention: true, isDirectMessage: true, id: '10'));

    $restored = app(ConversationStore::class)->messages($this->threadId, 'demo')->sole();

    expect($restored->isMention)->toBeTrue()
        ->and($restored->isDirectMessage)->toBeTrue()
        ->and(ThreadModel::query()->sole()->isDirectMessage())->toBeTrue();
});

it('lists the most recent profile of each human user', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($this->threadId, 'Hi', new User('U1', name: 'First Name'), new DateTimeImmutable, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message($this->threadId, 'Hi again', new User('U1', name: 'Renamed'), new DateTimeImmutable, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message($this->threadId, 'Hey', new User('U2'), new DateTimeImmutable, isDirectMessage: true, id: '3'));
    $thread->send('Welcome');

    $users = $thread->users();

    expect(collect($users)->pluck('id')->all())->toBe(['U2', 'U1'])
        ->and($users[1]->name)->toBe('Renamed');
});

it('rejects expired approvals at consumption time', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $continuation = new ApprovalContinuation(
        'demo',
        $this->threadId->encode(),
        'U1',
        new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable),
        'conversation-one',
        ['approval-one'],
        new SentMessage($this->threadId, 'M1'),
    );

    $coordination->putApproval('secret', $continuation);
    $this->travel(2)->hours();

    expect($coordination->consumeApproval('secret', 'demo', $this->threadId, 'U1'))->toBeNull();
});

it('resolves the database conversation store and honors a swapped binding', function (): void {
    expect(app(ConversationStore::class))->toBeInstanceOf(DatabaseConversationStore::class);

    $custom = new class(app(ThreadCoordinator::class)) extends DatabaseConversationStore {};

    app()->singleton(ConversationStore::class, fn (): ConversationStore => $custom);

    expect(app(ConversationStore::class))->toBe($custom);
});

it('publishes the package migrations', function (): void {
    expect(ServiceProvider::$publishGroups)->toHaveKey('converse-migrations');
});

it('uses the configured storage connection for transcript models', function (): void {
    config()->set('database.connections.converse-testing', config()->array('database.connections.testing'));
    config()->set('converse.storage.connection', 'converse-testing');

    expect((new ThreadModel)->getConnectionName())->toBe('converse-testing')
        ->and((new MessageModel)->getConnectionName())->toBe('converse-testing');
});

it('stores rows through swapped custom models', function (): void {
    ConverseManager::$threadModel = TranscriptTestThread::class;
    ConverseManager::$messageModel = TranscriptTestMessage::class;

    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->user, new DateTimeImmutable, isDirectMessage: true, id: '10'));

    expect(TranscriptTestMessage::query()->sole()->thread)->toBeInstanceOf(TranscriptTestThread::class)
        ->and($this->handled)->toBe(['Hello']);
});

class TranscriptTestThread extends ThreadModel {}

class TranscriptTestMessage extends MessageModel {}
