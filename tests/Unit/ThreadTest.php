<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('sends native ephemeral messages to the thread user', function (): void {
    $driver = new NativeEphemeralThreadDriver(['name' => 'slack']);
    $thread = new Thread(new ThreadId('slack', 'C1', 'T1'), $driver, app(ConversationStore::class), new User('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($message->id)->toBe('ephemeral-1')
        ->and($driver->ephemeral)->toHaveCount(1)
        ->and($driver->ephemeral[0]['to']->id)->toBe('U1')
        ->and($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('falls back to a direct message when ephemeral messages are unsupported', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'C1', 'T1'), $driver, app(ConversationStore::class), new User('U1'));

    $message = $thread->sendEphemeral('Private');

    expect($driver->opened)->toBe(['U1'])
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId']->connection)->toBe('telegram')
        ->and($driver->sent[0]['threadId']->channel)->toBe('direct-U1')
        ->and($driver->sent[0]['content'])->toBe('Private')
        ->and($message->threadId)->toEqual($driver->sent[0]['threadId']);
});

it('uses the current direct message when ephemeral messages are unsupported', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'U1'), $driver, app(ConversationStore::class), directMessage: true);

    $thread->sendEphemeral('Private');

    expect($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId'])->toEqual($thread->threadId());
});

it('requires an user when an ephemeral message must open a direct message', function (): void {
    $driver = new DirectMessageThreadDriver(['name' => 'telegram']);
    $thread = new Thread(new ThreadId('telegram', 'C1'), $driver, app(ConversationStore::class));

    expect(fn (): SentMessage => $thread->sendEphemeral('Private'))
        ->toThrow(UnsupportedCapabilityException::class, 'Unable to send an ephemeral message without a recipient.')
        ->and($driver->opened)->toBeEmpty()
        ->and($driver->sent)->toBeEmpty();
});

it('throws rather than posting publicly when direct messages are unsupported', function (): void {
    $driver = new ThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ConversationStore::class), new User('U1'));

    expect(fn (): SentMessage => $thread->sendEphemeral('Private'))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support ephemeral messages or direct messages.')
        ->and($driver->sent)->toBeEmpty();
});

it('deletes messages and removes reactions through supported drivers', function (): void {
    $driver = new MutableThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ConversationStore::class));
    $message = new SentMessage($thread->threadId(), 'M1');

    $thread->delete($message);
    $thread->removeReaction($message, Emoji::ThumbsUp);

    expect($driver->deleted)->toBe([$message])
        ->and($driver->removedReactions)->toBe([[$message, Emoji::ThumbsUp]]);
});

it('rejects unavailable message mutations', function (): void {
    $driver = new ThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ConversationStore::class));
    $message = new SentMessage($thread->threadId(), 'M1');

    expect(fn () => $thread->delete($message))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support deleting messages.')
        ->and(fn (): SentMessage => $thread->edit($message, 'Updated'))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support editing messages.')
        ->and(fn () => $thread->removeReaction($message, Emoji::ThumbsUp))
        ->toThrow(UnsupportedCapabilityException::class, 'The [custom] connection does not support removing reactions.');
});

it('reports the capabilities of the active driver', function (): void {
    $threadId = new ThreadId('custom', 'C1');
    $store = app(ConversationStore::class);
    $bare = new Thread($threadId, new ThreadDriver(['name' => 'custom']), $store);
    $mutable = new Thread($threadId, new MutableThreadDriver(['name' => 'custom']), $store);
    $ephemeral = new Thread($threadId, new NativeEphemeralThreadDriver(['name' => 'slack']), $store);
    $fake = new Thread($threadId, Converse::fake(), $store);

    expect(array_filter(Capability::cases(), $bare->supports(...)))->toBeEmpty()
        ->and($mutable->supports(Capability::DeleteMessage))->toBeTrue()
        ->and($mutable->supports(Capability::CreateReaction))->toBeTrue()
        ->and($mutable->supports(Capability::DeleteReaction))->toBeTrue()
        ->and($mutable->supports(Capability::UpdateMessage))->toBeFalse()
        ->and($ephemeral->supports(Capability::CreateEphemeralMessage))->toBeTrue()
        ->and($ephemeral->supports(Capability::CreateDirectMessage))->toBeTrue()
        ->and($fake->supports(Capability::UpdateMessage))->toBeTrue()
        ->and($fake->supports(Capability::GetUser))->toBeTrue()
        ->and($fake->supports(Capability::ListMessages))->toBeFalse();
});

it('collects deduplicated human users from the thread history', function (): void {
    $driver = new HistoryThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ConversationStore::class));

    expect(array_column($thread->users(), 'id'))->toBe(['U2', 'U1']);
});

it('falls back to the stored transcript when the driver has no history', function (): void {
    $threadId = new ThreadId('custom', 'C1', 'T1');
    $store = app(ConversationStore::class);
    $store->appendUserMessage('demo', new Message($threadId, 'Stored', new User('U1'), new DateTimeImmutable, id: 'M1'));

    $thread = new Thread($threadId, new EmptyHistoryThreadDriver(['name' => 'custom']), $store, bot: 'demo');

    expect(collect($thread->messages())->pluck('text')->all())->toBe(['Stored']);
});

it('surfaces a history failure instead of falling back to a partial transcript', function (): void {
    $threadId = new ThreadId('custom', 'C1', 'T1');
    $store = app(ConversationStore::class);
    $store->appendUserMessage('demo', new Message($threadId, 'Stored', new User('U1'), new DateTimeImmutable, id: 'M1'));

    $thread = new Thread($threadId, new FailingHistoryThreadDriver(['name' => 'custom']), $store, bot: 'demo');

    expect(fn (): array => iterator_to_array($thread->messages()))
        ->toThrow(RuntimeException::class, 'history unavailable');
});

it('reads driver history once when the messages are iterated more than once', function (): void {
    $driver = new HistoryThreadDriver(['name' => 'custom']);
    $thread = new Thread(new ThreadId('custom', 'C1'), $driver, app(ConversationStore::class));

    $messages = $thread->messages();

    expect(collect($messages)->pluck('text')->all())->toBe(['anonymous', 'me too', 'again', 'hello', 'hi'])
        ->and(collect($messages)->pluck('text')->all())->toBe(['anonymous', 'me too', 'again', 'hello', 'hi'])
        ->and($driver->reads)->toBe(1);
});

it('falls back to the plain user id when a driver has no mention syntax', function (): void {
    $thread = new Thread(new ThreadId('custom', 'C1'), new ThreadDriver(['name' => 'custom']), app(ConversationStore::class));

    expect($thread->mention(new User('U1')))->toBe('U1')
        ->and($thread->mention('U2'))->toBe('U2');
});

it('isolates meta for bot-bound threads while preserving botless meta', function (): void {
    $threadId = new ThreadId('custom', 'C1');
    $driver = new ThreadDriver(['name' => 'custom']);
    $store = app(ConversationStore::class);
    $legacy = new Thread($threadId, $driver, $store);
    $support = new Thread($threadId, $driver, $store, bot: 'support');
    $sales = new Thread($threadId, $driver, $store, bot: 'sales');

    $legacy->putMeta('shared', true);
    $support->putMeta('owner', 'support');
    $sales->putMeta('owner', 'sales');

    expect($support->meta())->toBe(['shared' => true, 'owner' => 'support'])
        ->and($sales->meta())->toBe(['shared' => true, 'owner' => 'sales'])
        ->and($legacy->meta())->toBe(['shared' => true]);
});

it('reports whether the bot sent a message in the thread', function (): void {
    $fake = Converse::fake();
    Converse::bot('demo')->connection('fake');

    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), bot: 'demo');
    $sent = $thread->send('Working on it...');

    expect($thread->hasSent($sent->id))->toBeTrue()
        ->and($thread->hasSent('never-sent'))->toBeFalse()
        ->and($fake->sent)->toHaveCount(1);
});

it('reports whether the bot started the thread', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $root = Converse::threadFor(new ThreadId('fake', 'C1'), bot: 'demo');
    $sent = $root->send('I opened this thread.');

    expect(Converse::threadFor(new ThreadId('fake', 'C1', $sent->id), bot: 'demo')->startedByBot())->toBeTrue()
        ->and(Converse::threadFor(new ThreadId('fake', 'C1', 'someone-else'), bot: 'demo')->startedByBot())->toBeFalse()
        ->and($root->startedByBot())->toBeFalse()
        ->and(Converse::threadFor(new ThreadId('fake', 'C1', $sent->id))->startedByBot())->toBeFalse();
});

it('resolves user info through the driver and falls back to null', function (): void {
    Converse::fake()->withUserInfo(new User('U1', 'Nuno'));
    Converse::bot('demo')->connection('fake');

    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), bot: 'demo');

    expect($thread->userInfo('U1')?->name)->toBe('Nuno')
        ->and($thread->userInfo(new User('U1'))?->name)->toBe('Nuno')
        ->and($thread->userInfo('U404'))->toBeNull()
        ->and($thread->userInfo(''))->toBeNull();
});

it('lists only stored attachments from the thread transcript', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('fake');

    $thread = Converse::threadFor(new ThreadId('fake', 'C1', 'T1'), bot: 'demo');

    expect($thread->attachments())->toBeEmpty()
        ->and($thread->attachments(5))->toBeEmpty();
});

class ThreadDriver extends Driver
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string}> */
    public array $sent = [];

    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $this->sent[] = ['threadId' => $threadId, 'content' => $content];

        return new SentMessage($threadId, 'sent-'.count($this->sent));
    }
}

class DirectMessageThreadDriver extends ThreadDriver implements SupportsCreateDirectMessages
{
    /** @var array<int, string> */
    public array $opened = [];

    public function openDirectMessage(string $recipient): ThreadId
    {
        $this->opened[] = $recipient;

        return new ThreadId('driver-connection', 'direct-'.$recipient);
    }
}

class NativeEphemeralThreadDriver extends DirectMessageThreadDriver implements SupportsCreateEphemeralMessages
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, to: User}> */
    public array $ephemeral = [];

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, User $to): SentMessage
    {
        $this->ephemeral[] = ['threadId' => $threadId, 'content' => $content, 'to' => $to];

        return new SentMessage($threadId, 'ephemeral-'.count($this->ephemeral));
    }
}

class HistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    public int $reads = 0;

    /** @return iterable<int, Message> */
    public function messages(ThreadId $threadId, ?int $limit = null, ?string $before = null): iterable
    {
        $this->reads++;

        yield new Message($threadId, 'anonymous', new User(''), new DateTimeImmutable);
        yield new Message($threadId, 'me too', new User('U2'), new DateTimeImmutable);
        yield new Message($threadId, 'again', new User('U1'), new DateTimeImmutable);
        yield new Message($threadId, 'hello', new User('bot', isBot: true), new DateTimeImmutable);
        yield new Message($threadId, 'hi', new User('U1'), new DateTimeImmutable);
    }
}

class MutableThreadDriver extends ThreadDriver implements SupportsCreateReactions, SupportsDeleteMessages, SupportsDeleteReactions
{
    /** @var array<int, SentMessage> */
    public array $deleted = [];

    /** @var array<int, array{SentMessage, Emoji|string}> */
    public array $removedReactions = [];

    public function delete(SentMessage $message): void
    {
        $this->deleted[] = $message;
    }

    public function react(SentMessage $message, Emoji|string $emoji): void {}

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->removedReactions[] = [$message, $emoji];
    }
}

class EmptyHistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    /** @return iterable<int, Message> */
    public function messages(ThreadId $threadId, ?int $limit = null, ?string $before = null): iterable
    {
        return [];
    }
}

class FailingHistoryThreadDriver extends ThreadDriver implements SupportsListMessages
{
    /** @return iterable<int, Message> */
    public function messages(ThreadId $threadId, ?int $limit = null, ?string $before = null): iterable
    {
        yield new Message($threadId, 'partial', new User('U1'), new DateTimeImmutable);

        throw new RuntimeException('history unavailable');
    }
}
