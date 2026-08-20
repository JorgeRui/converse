<?php

declare(strict_types=1);

namespace Laravel\Converse\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\ResolvesAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsTemplates;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use PHPUnit\Framework\Assert;

class ConverseFake implements Driver, ResolvesAttachments, SupportsAttachments, SupportsDirectMessages, SupportsEphemeralMessages, SupportsMessageDeletion, SupportsMessageEditing, SupportsReactions, SupportsReadReceipts, SupportsTemplates, SupportsTyping
{
    use Macroable;

    /**
     * @var array<int, array{threadId: ThreadId, content: Card|Markdown|string, attachments: array<int, Attachment>}>
     */
    public array $sent = [];

    /**
     * @var array<int, array{threadId: ThreadId, text: string}>
     */
    public array $streamed = [];

    /**
     * @var array<int, array{message: SentMessage, content: Card|Markdown|string}>
     */
    public array $edited = [];

    /** @var array<int, SentMessage> */
    public array $deleted = [];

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
        return $this->sendAttachments($threadId, $content, []);
    }

    public function openDirectMessage(string $recipient): ThreadId
    {
        return new ThreadId($this->connection(), 'direct-'.hash('sha256', $recipient));
    }

    public function recordDirectMessage(ThreadId $threadId, string $recipient): void
    {
        $this->directMessageRecipients[$threadId->encode()] = $recipient;
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        $this->sent[] = ['threadId' => $threadId, 'content' => $content, 'attachments' => $attachments];

        return new SentMessage($threadId, 'fake-'.++$this->nextId);
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array
    {
        return ['url' => $reference, 'headers' => []];
    }

    public function sendEphemeral(ThreadId $threadId, Card|Markdown|string $content, Author $to): SentMessage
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

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        $this->streamed[] = ['threadId' => $threadId, 'text' => collect($deltas)->implode('')];

        return new SentMessage($threadId, 'fake-'.++$this->nextId);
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
        $this->templates[] = compact('threadId', 'name', 'language', 'components');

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

    public function mention(Author|string $user): string
    {
        return '<@'.($user instanceof Author ? $user->id : $user).'>';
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
    public function assertDirectMessageSent(string $connection, Author|string $recipient, Closure|string|null $expected = null): void
    {
        $recipient = $recipient instanceof Author ? $recipient->id : $recipient;
        $records = array_values(array_filter(
            $this->sent,
            fn (array $record): bool => $record['threadId']->connection === $connection
                && ($this->directMessageRecipients[$record['threadId']->encode()] ?? null) === $recipient,
        ));

        Assert::assertTrue(
            $this->matches($records, 'content', $expected),
            "An expected direct message was not sent to [{$recipient}] on [{$connection}].",
        );
    }

    /**
     * @param  Closure(string, ThreadId): bool|string|null  $expected
     */
    public function assertStreamed(Closure|string|null $expected = null): void
    {
        Assert::assertTrue(
            $this->matches($this->streamed, 'text', $expected),
            'An expected stream was not sent.',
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
