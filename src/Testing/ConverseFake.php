<?php

declare(strict_types=1);

namespace Laravel\Converse\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use PHPUnit\Framework\Assert;

class ConverseFake implements Driver, SupportsCreateAttachments, SupportsCreateDirectMessages, SupportsCreateEphemeralMessages, SupportsCreateReactions, SupportsDeleteMessages, SupportsDeleteReactions, SupportsFindChannels, SupportsFindUsers, SupportsGetAttachments, SupportsGetUsers, SupportsUpdateMessages, SupportsUpdateStatuses
{
    /** @var array<string, User> */
    protected array $userInfo = [];

    /** @var array<string, string> */
    protected array $channels = [];

    /**
     * @var array<int, array{thread: Thread, content: Card|Markdown|string}>
     */
    protected array $sent = [];

    /**
     * @var array<int, array{message: SentMessage, content: Card|Markdown|string}>
     */
    protected array $edited = [];

    /** @var array<int, SentMessage> */
    protected array $deleted = [];

    /**
     * @var array<int, array{thread: Thread, attachment: Attachment, content: Card|Markdown|string}>
     */
    protected array $attachments = [];

    /** @var array<string, string> */
    protected array $downloads = [];

    /**
     * @var array<int, array{message: SentMessage, emoji: string}>
     */
    protected array $reactions = [];

    /**
     * @var array<int, array{message: SentMessage, emoji: string}>
     */
    protected array $removedReactions = [];

    /**
     * @var array<int, array{thread: Thread, status: string|null}>
     */
    protected array $typings = [];

    /**
     * @var array<string, string>
     */
    protected array $directMessageRecipients = [];

    protected int $nextId = 0;

    public function connection(): string
    {
        return 'fake';
    }

    public function platform(): string
    {
        return 'fake';
    }

    public function verify(Request $request): bool
    {
        return true;
    }

    public function withUserInfo(User ...$users): static
    {
        foreach ($users as $user) {
            $this->userInfo[$user->id()] = $user;
        }

        return $this;
    }

    public function getUser(string $id): ?User
    {
        return $this->userInfo[$id] ?? null;
    }

    /**
     * @param  array<string, string>  $channels
     */
    public function withChannels(array $channels): static
    {
        $this->channels = [...$this->channels, ...$channels];

        return $this;
    }

    public function findChannel(string $name): ?Thread
    {
        $id = $this->channels[$name] ?? null;

        return $id === null ? null : new Thread($this->connection(), $id);
    }

    public function findUser(string $username): ?User
    {
        $username = ltrim($username, '@');

        foreach ($this->userInfo as $user) {
            if ($user->username() === $username) {
                return $user;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, never>
     */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function createMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $this->sent[] = ['thread' => $thread, 'content' => $content];

        return new SentMessage($thread, 'fake-'.++$this->nextId);
    }

    public function withAttachmentContents(string $id, string $contents): static
    {
        $this->downloads[$id] = $contents;

        return $this;
    }

    public function getAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $contents = $this->downloads[(string) $attachment->id()] ?? 'fake-attachment-contents';

        if (strlen($contents) > $maxBytes) {
            throw new AttachmentTooLargeException;
        }

        return $contents;
    }

    public function createAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $this->attachments[] = [
            'thread' => $thread,
            'attachment' => $attachment,
            'content' => $caption ?? $attachment->label(),
        ];

        return new SentMessage($thread, 'fake-'.++$this->nextId);
    }

    public function createDirectMessage(string $recipient): Thread
    {
        return new Thread($this->connection(), 'direct-'.hash('sha256', $recipient));
    }

    public function recordDirectMessage(Thread $thread, string $recipient): void
    {
        $this->directMessageRecipients[$thread->encode()] = $recipient;
    }

    public function createEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        return $this->createMessage($thread, $content);
    }

    public function updateMessage(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $this->edited[] = ['message' => $message, 'content' => $content];

        return $message;
    }

    public function deleteMessage(SentMessage $message): void
    {
        $this->deleted[] = $message;
    }

    public function createReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->reactions[] = ['message' => $message, 'emoji' => Emoji::unicode($emoji)];
    }

    public function deleteReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->removedReactions[] = ['message' => $message, 'emoji' => Emoji::unicode($emoji)];
    }

    public function updateStatus(Thread $thread, ?string $messageId = null, ?string $status = null): void
    {
        $this->typings[] = ['thread' => $thread, 'status' => $status];
    }

    public function mention(User|string $user): string
    {
        return '<@'.($user instanceof User ? $user->id() : $user).'>';
    }

    /**
     * @return array<int, array{thread: Thread, content: Card|Markdown|string}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * @return array<int, array{message: SentMessage, content: Card|Markdown|string}>
     */
    public function edited(): array
    {
        return $this->edited;
    }

    /** @return array<int, SentMessage> */
    public function deleted(): array
    {
        return $this->deleted;
    }

    /**
     * @return array<int, array{thread: Thread, attachment: Attachment, content: Card|Markdown|string}>
     */
    public function attachments(): array
    {
        return $this->attachments;
    }

    /**
     * @return array<int, array{message: SentMessage, emoji: string}>
     */
    public function reactions(): array
    {
        return $this->reactions;
    }

    /**
     * @return array<int, array{message: SentMessage, emoji: string}>
     */
    public function removedReactions(): array
    {
        return $this->removedReactions;
    }

    /**
     * @return array<int, array{thread: Thread, status: string|null}>
     */
    public function typings(): array
    {
        return $this->typings;
    }

    /**
     * @param  Closure(Card|Markdown|string, Thread): bool|string|null  $expected
     */
    public function assertSent(Closure|string|null $expected = null): void
    {
        Assert::assertTrue(
            $this->matches($this->sent, 'content', $expected),
            'An expected message was not sent.',
        );
    }

    /**
     * @param  Closure(Card|Markdown|string, Thread): bool|string|null  $expected
     */
    public function assertAttachmentSent(Closure|string|null $expected = null): void
    {
        Assert::assertTrue(
            $this->matches($this->attachments, 'content', $expected),
            'An expected attachment was not sent.',
        );
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Messages were unexpectedly sent.');
    }

    /**
     * @param  Closure(Card|Markdown|string, Thread): bool|string|null  $expected
     */
    public function assertDirectMessageSent(string $connection, User|string $recipient, Closure|string|null $expected = null): void
    {
        $recipient = $recipient instanceof User ? $recipient->id() : $recipient;
        $records = array_filter(
            $this->sent,
            fn (array $record): bool => $record['thread']->connection() === $connection
                && ($this->directMessageRecipients[$record['thread']->encode()] ?? null) === $recipient,
        );

        Assert::assertTrue(
            $this->matches($records, 'content', $expected),
            "An expected direct message was not sent to [{$recipient}] on [{$connection}].",
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    protected function matches(array $records, string $field, Closure|string|null $expected): bool
    {
        if ($expected === null) {
            return $records !== [];
        }

        return array_any($records, function (array $record) use ($field, $expected): bool {
            $value = $record[$field];

            return $expected instanceof Closure
                ? $expected($value, $record['thread'])
                : Str::contains($value instanceof Card ? $value->fallbackText() : (string) $value, $expected);
        });
    }
}
