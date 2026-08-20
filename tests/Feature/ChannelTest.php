<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\ChannelId;
use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

it('navigates between a thread and its channel', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $author = new Author('U1');
    $thread = new Thread(new ThreadId('custom', 'C1', 'T1'), $driver, app(ConversationStore::class), $author, true);

    $channel = $thread->channel();
    $nextThread = $channel->thread('T2');

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->channelId)->toEqual(new ChannelId('custom', 'C1'))
        ->and($channel->author)->toBe($author)
        ->and($channel->isDirectMessage())->toBeTrue()
        ->and($nextThread->threadId)->toEqual(new ThreadId('custom', 'C1', 'T2'))
        ->and($nextThread->author)->toBe($author)
        ->and($nextThread->isDirectMessage())->toBeTrue();
});

it('sends channel messages and attachments at the channel root', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $channel = new Channel(new ChannelId('custom', 'C1'), $driver, app(ConversationStore::class));

    $channel->send('Announcement', [Attachment::fromContent('bytes', 'report.txt')]);

    expect($driver->sent)->toHaveCount(1)
        ->and($driver->sent[0]['threadId'])->toEqual(new ThreadId('custom', 'C1'))
        ->and($driver->sent[0]['attachments'])->toHaveCount(1);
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
        ->and(array_column(iterator_to_array($channel->allMessages()), 'text'))->toBe(['oldest', 'newest'])
        ->and($channel->info()?->toArray())->toBe([
            'id' => 'C1',
            'name' => 'general',
            'is_direct_message' => false,
            'member_count' => 12,
            'raw' => [],
        ])
        ->and($channel->mention(new Author('U1')))->toBe('U1')
        ->and($channel->meta('scope'))->toBe('channel')
        ->and($thread->meta('scope'))->toBe('thread')
        ->and($driver->typed)->toEqual([new ThreadId('custom', 'C1')])
        ->and(new Channel(new ChannelId('custom', 'C2'), new BasicChannelDriver(['name' => 'custom']), $store)->info())->toBeNull();
});

it('sends channel-scoped ephemeral messages to an explicit recipient', function (): void {
    $driver = new ActiveChannelDriver(['name' => 'custom']);
    $channel = new Channel(new ChannelId('custom', 'C1'), $driver, app(ConversationStore::class));

    $channel->sendEphemeral('Private', new Author('U1'));

    expect($driver->ephemeral)->toHaveCount(1)
        ->and($driver->ephemeral[0]['threadId'])->toEqual(new ThreadId('custom', 'C1'))
        ->and($driver->ephemeral[0]['to']->id)->toBe('U1');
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

class ActiveChannelDriver extends BasicChannelDriver implements SupportsAttachments, SupportsChannelInfo, SupportsDirectMessages, SupportsEphemeralMessages, SupportsHistory, SupportsTyping
{
    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, attachments: array<int, Attachment>}> */
    public array $sent = [];

    /** @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, to: Author}> */
    public array $ephemeral = [];

    /** @var array<int, ThreadId> */
    public array $typed = [];

    /** @param array<int, Attachment> $attachments */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        $this->sent[] = ['threadId' => $threadId, 'content' => $content, 'attachments' => $attachments];

        return new SentMessage($threadId, 'M1');
    }

    /** @return array{url: string, headers: array<string, string>} */
    public function attachment(string $reference): array
    {
        return ['url' => $reference, 'headers' => []];
    }

    public function channelInfo(ChannelId $channelId): ChannelInfo
    {
        return new ChannelInfo($channelId->channel, 'general', false, 12);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId('custom', 'D'.$recipient);
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage
    {
        $this->ephemeral[] = ['threadId' => $threadId, 'content' => $content, 'to' => $to];

        return new SentMessage($threadId, 'E1');
    }

    /** @return iterable<int, Message> */
    public function messages(ThreadId $threadId): iterable
    {
        return array_reverse(iterator_to_array($this->allMessages($threadId), false));
    }

    /** @return iterable<int, Message> */
    public function allMessages(ThreadId $threadId): iterable
    {
        yield new Message($threadId, 'oldest', new Author('U1'));
        yield new Message($threadId, 'newest', new Author('U2'));
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        $this->typed[] = $threadId;
    }
}
