<?php

declare(strict_types=1);

namespace Laravel\Converse\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Contracts\SupportsAttachments;
use Laravel\Converse\Contracts\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsStreaming;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\Emoji;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

class ConverseFake implements Driver, SupportsAttachments, SupportsEphemeralMessages, SupportsHistory, SupportsInlineResponses, SupportsReactions, SupportsStreaming, SupportsTyping
{
    /**
     * @var array<int, array{threadId: ThreadId, content: Card|string, attachments: array<int, Attachment>}>
     */
    public array $sent = [];

    /**
     * @var array<int, array{threadId: ThreadId, text: string}>
     */
    public array $streamed = [];

    /**
     * @var array<int, array{message: SentMessage, content: Card|string}>
     */
    public array $edited = [];

    /**
     * @var array<int, array{message: SentMessage, emoji: string}>
     */
    public array $reactions = [];

    protected int $nextId = 0;

    public function connection(): string
    {
        return 'fake';
    }

    public function platform(): string
    {
        return 'fake';
    }

    public function handles(Request $request): bool
    {
        return true;
    }

    public function verify(Request $request): bool
    {
        return true;
    }

    public function respond(Request $request): ?Response
    {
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

    public function send(ThreadId $threadId, Card|string $content): SentMessage
    {
        return $this->sendAttachments($threadId, $content, []);
    }

    /**
     * @param  array<int, Attachment>  $attachments
     */
    public function sendAttachments(ThreadId $threadId, Card|string $content, array $attachments): SentMessage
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

    public function sendEphemeral(ThreadId $threadId, Card|string $content, ?Author $to = null): SentMessage
    {
        return $this->send($threadId, $content);
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        $this->edited[] = ['message' => $message, 'content' => $content];

        return $message;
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

    public function typing(ThreadId $threadId): void {}

    /**
     * @return iterable<int, never>
     */
    public function messages(ThreadId $threadId): iterable
    {
        return [];
    }

    /**
     * @param  Closure(Card|string, ThreadId): bool|string|null  $expected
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

        return collect($records)->contains(function (array $record) use ($field, $expected): bool {
            $value = $record[$field];

            $text = $value instanceof Card ? $value->fallbackText() : (string) $value;

            $matched = $expected instanceof Closure
                ? $expected($value, $record['threadId'])
                : Str::contains($text, $expected);

            return $matched;
        });
    }
}
