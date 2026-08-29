<?php

declare(strict_types=1);

namespace Laravel\Converse\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsCreateTemplateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;
use PHPUnit\Framework\Assert;

class ConverseFake implements Driver, SupportsCreateAttachments, SupportsCreateDirectMessages, SupportsCreateEphemeralMessages, SupportsCreateReactions, SupportsCreateReadReceipts, SupportsCreateTemplateMessages, SupportsDeleteMessages, SupportsDeleteReactions, SupportsGetAttachments, SupportsGetUsers, SupportsUpdateMessages, SupportsUpdateStatuses
{
    use Macroable;

    /** @var array<string, User> */
    protected array $userInfo = [];

    /**
     * @var array<int, array{threadId: ThreadId, content: Card|Markdown|string}>
     */
    public array $sent = [];

    /**
     * @var array<int, array{message: SentMessage, content: Card|Markdown|string}>
     */
    public array $edited = [];

    /** @var array<int, SentMessage> */
    public array $deleted = [];

    /**
     * @var array<int, array{threadId: ThreadId, attachment: Attachment, content: Card|Markdown|string}>
     */
    public array $attachments = [];

    /** @var array<string, string> */
    protected array $downloads = [];

    /**
     * @var array<int, array{message: SentMessage, emoji: string}>
     */
    public array $reactions = [];

    /**
     * @var array<int, array{message: SentMessage, emoji: string}>
     */
    public array $removedReactions = [];

    /**
     * @var array<int, array{threadId: ThreadId, name: string, language: string, components: array<int, array<string, mixed>>}>
     */
    public array $templates = [];

    /** @var array<int, string> */
    public array $readReceipts = [];

    /**
     * @var array<int, array{threadId: ThreadId, status: string|null}>
     */
    public array $typings = [];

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
            $this->userInfo[$user->id] = $user;
        }

        return $this;
    }

    public function userInfo(string $id): ?User
    {
        return $this->userInfo[$id] ?? null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, never>
     */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        $this->sent[] = ['threadId' => $threadId, 'content' => $content];

        return new SentMessage($threadId, 'fake-'.++$this->nextId);
    }

    public function withAttachmentContents(string $id, string $contents): static
    {
        $this->downloads[$id] = $contents;

        return $this;
    }

    public function download(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $contents = $this->downloads[(string) $attachment->id] ?? 'fake-attachment-contents';

        if (strlen($contents) > $maxBytes) {
            throw new AttachmentTooLargeException;
        }

        return $contents;
    }

    public function sendAttachment(ThreadId $threadId, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $this->attachments[] = [
            'threadId' => $threadId,
            'attachment' => $attachment,
            'content' => $caption ?? $attachment->label(),
        ];

        return new SentMessage($threadId, 'fake-'.++$this->nextId);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId($this->connection(), 'direct-'.hash('sha256', $recipient));
    }

    public function recordDirectMessage(ThreadId $threadId, string $recipient): void
    {
        $this->directMessageRecipients[$threadId->encode()] = $recipient;
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, User $to): SentMessage
    {
        return $this->send($threadId, $content);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $this->edited[] = ['message' => $message, 'content' => $content];

        return $message;
    }

    public function delete(SentMessage $message): void
    {
        $this->deleted[] = $message;
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->reactions[] = ['message' => $message, 'emoji' => Emoji::unicode($emoji)];
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->removedReactions[] = ['message' => $message, 'emoji' => Emoji::unicode($emoji)];
    }

    /** @param  array<int, array<string, mixed>>  $components */
    public function sendTemplate(ThreadId $threadId, string $name, string $language, array $components = []): SentMessage
    {
        $this->templates[] = ['threadId' => $threadId, 'name' => $name, 'language' => $language, 'components' => $components];

        return new SentMessage($threadId, 'fake-'.++$this->nextId);
    }

    public function markAsRead(string $messageId): void
    {
        $this->readReceipts[] = $messageId;
    }

    public function typing(ThreadId $threadId, ?string $messageId = null, ?string $status = null): void
    {
        $this->typings[] = ['threadId' => $threadId, 'status' => $status];
    }

    public function mention(User|string $user): string
    {
        return '<@'.($user instanceof User ? $user->id : $user).'>';
    }

    /**
     * @param  Closure(Card|Markdown|string, ThreadId): bool|string|null  $expected
     */
    public function assertSent(Closure|string|null $expected = null): void
    {
        Assert::assertTrue(
            $this->matches($this->sent, 'content', $expected),
            'An expected message was not sent.',
        );
    }

    /**
     * @param  Closure(Card|Markdown|string, ThreadId): bool|string|null  $expected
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

    public function assertTemplateSent(string $name, ?string $language = null): void
    {
        Assert::assertTrue(
            array_any($this->templates, fn (array $template): bool => $template['name'] === $name
                && ($language === null || $template['language'] === $language)),
            "The [{$name}] template was not sent.",
        );
    }

    public function assertMarkedAsRead(string $messageId): void
    {
        Assert::assertContains($messageId, $this->readReceipts, 'The message was not marked as read.');
    }

    /**
     * @param  Closure(Card|Markdown|string, ThreadId): bool|string|null  $expected
     */
    public function assertDirectMessageSent(string $connection, User|string $recipient, Closure|string|null $expected = null): void
    {
        $recipient = $recipient instanceof User ? $recipient->id : $recipient;
        $records = array_filter(
            $this->sent,
            fn (array $record): bool => $record['threadId']->connection === $connection
                && ($this->directMessageRecipients[$record['threadId']->encode()] ?? null) === $recipient,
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
                ? $expected($value, $record['threadId'])
                : Str::contains($value instanceof Card ? $value->fallbackText() : (string) $value, $expected);
        });
    }
}
