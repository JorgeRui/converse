<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\Command;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Message;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\ConversationStoreManager;
use Laravel\Converse\Storage\DatabaseConversationStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\ThreadId;

beforeEach(function (): void {
    $this->fake = Converse::fake();
    $this->handled = [];
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text;
    };

    Converse::bot('demo', DirectMessageHandler::class)->connection('fake');

    $this->store = app(ConversationStore::class);
    $this->coordination = app(ThreadCoordinator::class);
    $this->threadId = new ThreadId('fake', 'C1', 'T1');
    $this->author = new Author('U1', name: 'Uma');
});

afterEach(function (): void {
    ConverseManager::$threadModel = ThreadModel::class;
    ConverseManager::$messageModel = MessageModel::class;
});

it('persists inbound messages with their raw payload', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->author, isDirectMessage: true, id: '10', raw: ['update' => 1]));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello'])
        ->and($row->getAttribute('role'))->toBe('user')
        ->and($row->getAttribute('platform_message_id'))->toBe('10')
        ->and($row->getAttribute('text'))->toBe('Hello')
        ->and($row->getAttribute('author')['id'])->toBe('U1')
        ->and($row->getAttribute('raw'))->toBe(['update' => 1])
        ->and($row->getAttribute('processed_at'))->not->toBeNull()
        ->and($row->thread->getAttribute('bot'))->toBe('demo')
        ->and($row->thread->getAttribute('last_activity_at'))->not->toBeNull();
});

it('ignores replayed messages even after the cache is flushed', function (): void {
    $message = fn (): Message => new Message($this->threadId, 'Hello', $this->author, isDirectMessage: true, id: '10');

    Converse::incoming('demo', $message());
    Cache::flush();
    Converse::incoming('demo', $message());

    expect($this->handled)->toBe(['Hello'])
        ->and(MessageModel::query()->count())->toBe(1);
});

it('reprocesses an edited message and resets its row', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->author, isDirectMessage: true, id: '10', eventId: 'e1'));
    Converse::incoming('demo', new Message($this->threadId, 'Hello!', $this->author, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable));

    $row = MessageModel::query()->sole();

    expect($this->handled)->toBe(['Hello', 'Hello!'])
        ->and($row->getAttribute('text'))->toBe('Hello!')
        ->and($row->getAttribute('edited_at'))->not->toBeNull()
        ->and($row->getAttribute('processed_at'))->not->toBeNull();
});

it('processes buffered messages after the cache is flushed away', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    Converse::incoming('demo', new Message($this->threadId, 'First', $this->author, isDirectMessage: true, id: '1'));
    Cache::flush();
    Converse::incoming('demo', new Message($this->threadId, 'Second', $this->author, isDirectMessage: true, id: '2'));

    $owner = $this->coordination->concurrencyState('demo', $this->threadId)['owner'];
    new ProcessPendingMessages('demo', $this->threadId, $owner)->handle(app(ConcurrencyManager::class));

    expect($this->handled)->toBe(['Second'])
        ->and($this->store->pendingMessages('demo', $this->threadId))->toBeEmpty()
        ->and(MessageModel::query()->whereNull('processed_at')->count())->toBe(0);
});

it('leaves a message pending when an edit lands mid-processing', function (): void {
    $this->store->appendUserMessage('demo', new Message($this->threadId, 'Hello', $this->author, id: '10'));

    $batch = $this->store->pendingMessages('demo', $this->threadId);

    $this->store->appendUserMessage('demo', new Message($this->threadId, 'Hello!', $this->author, id: '10', editedAt: new DateTimeImmutable));
    $this->store->completePendingMessages('demo', $this->threadId, $batch);

    expect($this->store->pendingMessages('demo', $this->threadId))->toHaveCount(1);
});

it('records commands in the transcript', function (): void {
    Converse::incoming('demo', new Command($this->threadId, 'start', $this->author, 'hello', id: 'c1'));

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('/start hello')
        ->and($row->getAttribute('role'))->toBe('user')
        ->and($row->getAttribute('processed_at'))->not->toBeNull();
});

it('applies message updates and deletes to the transcript', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->author, isDirectMessage: true, id: '10'));

    Converse::incoming('demo', new MessageUpdated(
        new Message($this->threadId, 'Edited', $this->author, isDirectMessage: true, id: '10', eventId: 'e2', editedAt: new DateTimeImmutable),
    ));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Edited');

    Converse::incoming('demo', new MessageDeleted($this->threadId, '10', $this->author, id: 'e3', isDirectMessage: true));

    expect(MessageModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(1);
});

it('records outbound messages', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $thread->send('Hi there');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('role'))->toBe('assistant')
        ->and($row->getAttribute('text'))->toBe('Hi there')
        ->and($row->getAttribute('author')['is_current_bot'])->toBeTrue()
        ->and($row->getAttribute('processed_at'))->not->toBeNull();
});

it('records a card send using its fallback text', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->send(Card::make('Approval required'));

    expect(MessageModel::query()->sole()->getAttribute('text'))->toBe('Approval required');
});

it('records only the final text for a stream', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->stream(['Hel', 'lo']);

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('Hello')
        ->and($row->getAttribute('role'))->toBe('assistant');
});

it('records templates by name with their definition', function (): void {
    Converse::bot('demo')->thread('fake', 'C1', 'T1')->sendTemplate('welcome', 'en');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('welcome')
        ->and($row->getAttribute('meta')['template']['language'])->toBe('en');
});

it('applies outbound edits and deletes to the transcript', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    $sent = $thread->send('Hi');
    $thread->edit($sent, 'Bye');

    $row = MessageModel::query()->sole();

    expect($row->getAttribute('text'))->toBe('Bye')
        ->and($row->getAttribute('edited_at'))->not->toBeNull();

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

    Converse::incoming('demo', new Message($this->threadId, 'Question', $this->author, isDirectMessage: true, id: '1'));
    $thread->send('Answer');

    $newest = collect($thread->messages());
    $oldest = collect($thread->allMessages());

    expect($newest->pluck('text')->all())->toBe(['Answer', 'Question'])
        ->and($oldest->pluck('text')->all())->toBe(['Question', 'Answer'])
        ->and($oldest->first()->author->id)->toBe('U1');
});

it('reads channel history across every thread in the channel', function (): void {
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T1'), 'One', $this->author, isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C1', 'T2'), 'Two', $this->author, isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message(new ThreadId('fake', 'C9', 'T1'), 'Elsewhere', $this->author, isDirectMessage: true, id: '3'));

    $channel = Converse::channelFor(new ChannelId('fake', 'C1'), bot: 'demo');

    expect(collect($channel->allMessages())->pluck('text')->all())->toBe(['One', 'Two']);
});

it('lists first-seen participants excluding bots', function (): void {
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', new Message($this->threadId, 'Hi', new Author('U1', name: 'First Name'), isDirectMessage: true, id: '1'));
    Converse::incoming('demo', new Message($this->threadId, 'Hi again', new Author('U1', name: 'Renamed'), isDirectMessage: true, id: '2'));
    Converse::incoming('demo', new Message($this->threadId, 'Hey', new Author('U2'), isDirectMessage: true, id: '3'));
    $thread->send('Welcome');

    $participants = $thread->participants();

    expect(collect($participants)->pluck('id')->all())->toBe(['U1', 'U2'])
        ->and($participants[0]->name)->toBe('First Name');
});

it('rejects expired approvals at consumption time', function (): void {
    $continuation = new ApprovalContinuation(
        'demo',
        $this->threadId->encode(),
        'U1',
        new Message($this->threadId, 'Hello', $this->author),
        'conversation-one',
        ['approval-one'],
        new SentMessage($this->threadId, 'M1'),
    );

    $this->coordination->putApproval('secret', $continuation);
    $this->travel(2)->hours();

    expect($this->coordination->consumeApproval('secret', 'demo', $this->threadId, 'U1'))->toBeNull();
});

it('prunes threads and messages past the retention period', function (): void {
    config()->set('converse.storage.retention_days', 30);

    $this->store->appendUserMessage('demo', new Message($this->threadId, 'Old', $this->author, id: '1'));
    ThreadModel::query()->update(['last_activity_at' => Date::now()->subDays(60)]);
    MessageModel::query()->update(['sent_at' => Date::now()->subDays(60)]);

    $this->artisan('model:prune', ['--model' => [ThreadModel::class, MessageModel::class]])->assertSuccessful();

    expect(ThreadModel::query()->count())->toBe(0)
        ->and(MessageModel::withTrashed()->count())->toBe(0);
});

it('prunes soft-deleted messages past retention', function (): void {
    config()->set('converse.storage.retention_days', 30);

    $this->store->appendUserMessage('demo', new Message($this->threadId, 'Old', $this->author, id: '1'));
    MessageModel::query()->update(['sent_at' => Date::now()->subDays(60), 'deleted_at' => Date::now()->subDays(60)]);

    $this->artisan('model:prune', ['--model' => [MessageModel::class]])->assertSuccessful();

    expect(MessageModel::withTrashed()->count())->toBe(0)
        ->and(ThreadModel::query()->count())->toBe(1);
});

it('resolves the conversation store through the storage manager', function (): void {
    expect(app(ConversationStore::class))->toBeInstanceOf(DatabaseConversationStore::class);

    $custom = new class(app(ThreadCoordinator::class), app(BotRegistrar::class), app('filesystem')) extends DatabaseConversationStore {};

    app(ConversationStoreManager::class)->extend('custom', fn (): ConversationStore => $custom);
    config()->set('converse.storage.driver', 'custom');
    app()->forgetInstance(ConversationStore::class);

    expect(app(ConversationStore::class))->toBe($custom);
});

it('publishes the package migrations', function (): void {
    expect(ServiceProvider::$publishGroups)->toHaveKey('converse-migrations');
});

it('stores rows through swapped custom models', function (): void {
    ConverseManager::$threadModel = TranscriptTestThread::class;
    ConverseManager::$messageModel = TranscriptTestMessage::class;

    Converse::incoming('demo', new Message($this->threadId, 'Hello', $this->author, isDirectMessage: true, id: '10'));

    expect(TranscriptTestMessage::query()->sole()->thread)->toBeInstanceOf(TranscriptTestThread::class)
        ->and($this->handled)->toBe(['Hello']);
});

class TranscriptTestThread extends ThreadModel {}

class TranscriptTestMessage extends MessageModel {}

it('stores inbound attachments on the disk configured for the bot', function (): void {
    Storage::fake('archive');
    Http::fake(['https://files.test/*' => Http::response('report-bytes')]);

    Converse::bot('archivist', DirectMessageHandler::class)->connection('fake')->storeAttachments('archive');

    Converse::incoming('archivist', new Message($this->threadId, 'See this', $this->author, isDirectMessage: true, id: '20', attachments: [
        Attachment::fromConnection('fake', 'https://files.test/report.pdf', name: 'report.pdf'),
    ]));

    $source = MessageModel::query()->sole()->getAttribute('attachments')[0]['source'];

    Storage::disk('archive')->assertExists($source['value']);

    expect($source['type'])->toBe('disk')
        ->and($source['context'])->toBe('archive')
        ->and($source['value'])->toStartWith('converse/')
        ->and(Storage::disk('archive')->get($source['value']))->toBe('report-bytes');
});

it('keeps the platform pointer when storing an inbound attachment fails', function (): void {
    Exceptions::fake();
    Storage::fake('archive');
    Http::fake(['https://files.test/*' => Http::response('nope', 500)]);

    Converse::bot('archivist', DirectMessageHandler::class)->connection('fake')->storeAttachments('archive');

    Converse::incoming('archivist', new Message($this->threadId, 'See this', $this->author, isDirectMessage: true, id: '20', attachments: [
        Attachment::fromConnection('fake', 'https://files.test/report.pdf', name: 'report.pdf'),
    ]));

    $source = MessageModel::query()->sole()->getAttribute('attachments')[0]['source'];

    expect($source['type'])->toBe('connection')
        ->and($source['value'])->toBe('https://files.test/report.pdf')
        ->and(Storage::disk('archive')->allFiles())->toBeEmpty();

    Exceptions::assertReported(RequestException::class);
});

it('stores outbound attachments alongside the assistant message', function (): void {
    Storage::fake('archive');

    Converse::bot('archivist', DirectMessageHandler::class)->connection('fake')->storeAttachments('archive');

    Converse::bot('archivist')->thread('fake', 'C1', 'T1')->send('Here you go', [
        Attachment::fromContent('annual-report', 'annual.txt'),
    ]);

    $source = MessageModel::query()->where('role', 'assistant')->sole()->getAttribute('attachments')[0]['source'];

    expect($source['type'])->toBe('disk')
        ->and(Storage::disk('archive')->get($source['value']))->toBe('annual-report');
});

it('leaves attachments lazy for bots that do not store them', function (): void {
    Converse::incoming('demo', new Message($this->threadId, 'See this', $this->author, isDirectMessage: true, id: '20', attachments: [
        Attachment::fromConnection('fake', 'https://files.test/report.pdf', name: 'report.pdf'),
    ]));

    $source = MessageModel::query()->sole()->getAttribute('attachments')[0]['source'];

    expect($source['type'])->toBe('connection')
        ->and($source['value'])->toBe('https://files.test/report.pdf');
});

it('stores attachments for every bot when a disk is configured', function (): void {
    Storage::fake('archive');
    Http::fake(['https://files.test/*' => Http::response('report-bytes')]);
    config()->set('converse.attachments.disk', 'archive');

    Converse::incoming('demo', new Message($this->threadId, 'See this', $this->author, isDirectMessage: true, id: '20', attachments: [
        Attachment::fromConnection('fake', 'https://files.test/report.pdf', name: 'report.pdf'),
    ]));

    $source = MessageModel::query()->sole()->getAttribute('attachments')[0]['source'];

    expect($source['type'])->toBe('disk')
        ->and($source['context'])->toBe('archive');
});
