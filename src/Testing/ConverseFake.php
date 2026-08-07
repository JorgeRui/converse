<?php

declare(strict_types=1);

namespace Laravel\Converse\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Contracts\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Contracts\SupportsReactions;
use Laravel\Converse\Contracts\SupportsStreaming;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\SentMessage;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

class ConverseFake implements Driver, SupportsEphemeralMessages, SupportsHistory, SupportsInlineResponses, SupportsReactions, SupportsStreaming, SupportsTyping
{
    /**
     * @var array<int, array{key: ConversationKey, content: Card|string}>
     */
    public array $sent = [];

    /**
     * @var array<int, array{key: ConversationKey, text: string}>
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

    public function send(ConversationKey $key, Card|string $content): SentMessage
    {
        $this->sent[] = ['key' => $key, 'content' => $content];

        return new SentMessage($key, 'fake-'.++$this->nextId);
    }

    public function sendEphemeral(ConversationKey $key, Card|string $content, ?Author $to = null): SentMessage
    {
        return $this->send($key, $content);
    }

    public function edit(SentMessage $message, Card|string $content): SentMessage
    {
        $this->edited[] = ['message' => $message, 'content' => $content];

        return $message;
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ConversationKey $key, iterable $deltas): SentMessage
    {
        $this->streamed[] = ['key' => $key, 'text' => collect($deltas)->implode('')];

        return new SentMessage($key, 'fake-'.++$this->nextId);
    }

    public function react(SentMessage $message, string $emoji): void
    {
        $this->reactions[] = ['message' => $message, 'emoji' => $emoji];
    }

    public function typing(ConversationKey $key): void {}

    /**
     * @return iterable<int, never>
     */
    public function messages(ConversationKey $key): iterable
    {
        return [];
    }

    /**
     * @param  Closure(Card|string, ConversationKey): bool|string|null  $expected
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
     * @param  Closure(string, ConversationKey): bool|string|null  $expected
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
                ? $expected($value, $record['key'])
                : Str::contains($text, $expected);

            return $matched;
        });
    }
}
