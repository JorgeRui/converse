<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ChannelInfo;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

it('navigates between a thread and its channel', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $user = new User('U1');
    $thread = new Thread(new ThreadId('custom', 'C1', 'T1'), $driver, app(ConversationStore::class), $user, true);

    $channel = $thread->channel();
    $nextThread = $channel->thread('T2');

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->channelId())->toEqual(new ChannelId('custom', 'C1'))
        ->and($channel->user())->toBe($user)
        ->and($channel->isDirectMessage())->toBeTrue()
        ->and($nextThread->threadId())->toEqual(new ThreadId('custom', 'C1', 'T2'))
        ->and($nextThread->user())->toBe($user)
        ->and($nextThread->isDirectMessage())->toBeTrue();
});

it('sends channel messages at the channel root', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $channel = new Channel(new ChannelId('custom', 'C1'), $driver, app(ConversationStore::class));

    $channel->send('Announcement');

    expect($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId'])->toEqual(new ThreadId('custom', 'C1'))
        ->and($driver->sent[0]['content'])->toBe('Announcement');
});

it('exposes channel history, metadata, typing, mentions, and isolated meta', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $store = app(ConversationStore::class);
    $thread = new Thread(new ThreadId('custom', 'C1', 'T1'), $driver, $store);
    $channel = $thread->channel();

    $thread->putMeta('scope', 'thread');
    $channel->putMeta('scope', 'channel');
    $channel->typing();

    expect(array_column(iterator_to_array($channel->messages()), 'text'))->toBe(['newest', 'oldest'])
        ->and($channel->info()?->toArray())->toBe([
            'id' => 'C1',
            'name' => 'general',
            'is_direct_message' => false,
            'member_count' => 12,
            'raw' => [],
        ])
        ->and($channel->mention(new User('U1')))->toBe('U1')
        ->and($channel->meta('scope'))->toBe('channel')
        ->and($thread->meta('scope'))->toBe('thread')
        ->and($driver->typed)->toEqual([new ThreadId('custom', 'C1')])
        ->and(new Channel(new ChannelId('custom', 'C2'), new BasicChannelDriver(['name' => 'custom']), $store)->info())->toBeNull();
});

it('sends channel-scoped ephemeral messages to an explicit recipient', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $channel = new Channel(new ChannelId('custom', 'C1'), $driver, app(ConversationStore::class));

    $channel->sendEphemeral('Private', new User('U1'));

    expect($driver->ephemeral)->toHaveCount(1)
        ->and($driver->ephemeral[0]['threadId'])->toEqual(new ThreadId('custom', 'C1'))
        ->and($driver->ephemeral[0]['to']->id)->toBe('U1');
});

it('exposes the connection and platform behind the channel', function (): void {
    $channel = new Channel(new ChannelId('custom', 'C1'), new ActiveChannelDriver(['name' => 'custom']), app(ConversationStore::class));

    expect($channel->connection())->toBe('custom')
        ->and($channel->platform())->toBe('custom');
});

it('reports the capabilities of the driver behind the channel', function (): void {
    $active = new Channel(new ChannelId('custom', 'C1'), new ActiveChannelDriver(['name' => 'custom']), app(ConversationStore::class));
    $basic = new Channel(new ChannelId('custom', 'C1'), new BasicChannelDriver(['name' => 'custom']), app(ConversationStore::class));

    expect($active->supports(Capability::GetChannel))->toBeTrue()
        ->and($active->supports(Capability::ListMessages))->toBeTrue()
        ->and($basic->supports(Capability::GetChannel))->toBeFalse()
        ->and($basic->supports(Capability::ListMessages))->toBeFalse();
});

it('forgets channel-scoped meta', function (): void {
    $channel = new Channel(new ChannelId('custom', 'C1'), new ActiveChannelDriver(['name' => 'custom']), app(ConversationStore::class));

    $channel->putMeta('scope', 'channel');
    $channel->forgetMeta('scope');

    expect($channel->meta('scope'))->toBeNull();
});

class BasicChannelDriver extends Driver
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

        return new SentMessage($threadId, 'M1');
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}

class ActiveChannelDriver extends BasicChannelDriver implements SupportsCreateDirectMessages, SupportsCreateEphemeralMessages, SupportsGetChannels, SupportsListMessages, SupportsUpdateStatuses
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, to: User}> */
    public array $ephemeral = [];

    /** @var array<int, ThreadId> */
    public array $typed = [];

    public function channelInfo(ChannelId $channelId): ChannelInfo
    {
        return new ChannelInfo($channelId->channel, 'general', false, 12);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId('custom', 'D'.$recipient);
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, User $to): SentMessage
    {
        $this->ephemeral[] = ['threadId' => $threadId, 'content' => $content, 'to' => $to];

        return new SentMessage($threadId, 'E1');
    }

    /** @return iterable<int, Message> */
    public function messages(ThreadId $threadId, ?int $limit = null, ?string $before = null): iterable
    {
        yield new Message($threadId, 'newest', new User('U2'), new DateTimeImmutable);
        yield new Message($threadId, 'oldest', new User('U1'), new DateTimeImmutable);
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        $this->typed[] = $threadId;
    }
}
