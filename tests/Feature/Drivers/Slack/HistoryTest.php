<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('fetches thread history from conversations.replies', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'messages' => [
        ['ts' => '1700.0', 'user' => 'U123', 'text' => 'question'],
        ['ts' => '1700.1', 'bot_id' => 'B1', 'text' => 'answer'],
    ]])]);

    $messages = iterator_to_array($this->driver->messages(new ThreadId('slack', 'C123', '1700.0')));

    expect($messages)->toHaveCount(2)
        ->and($messages[0]->text)->toBe('answer')
        ->and($messages[0]->author->isBot)->toBeTrue()
        ->and($messages[1]->text)->toBe('question')
        ->and($messages[1]->id)->toBe('1700.0')
        ->and($messages[1]->sentAt?->getTimestamp())->toBe(1700);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.replies')
        && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
        && $request->data() === ['channel' => 'C123', 'ts' => '1700.0', 'limit' => 200]);
});

it('recognizes current bot history before callbacks with one identity lookup', function (): void {
    Http::fake([
        'slack.com/api/conversations.replies' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700.0', 'user' => 'UBOT', 'text' => 'by user identity'],
            ['ts' => '1700.1', 'bot_id' => 'BSELF', 'text' => 'by bot identity'],
            ['ts' => '1700.2', 'bot_id' => 'BOTHER', 'text' => 'other bot'],
        ]]),
        'slack.com/api/auth.test' => Http::response([
            'ok' => true,
            'user_id' => 'UBOT',
            'bot_id' => 'BSELF',
        ]),
    ]);

    $messages = iterator_to_array($this->driver->allMessages(new ThreadId('slack', 'C123', '1700.0')));

    expect($messages[0]->author->isCurrentBot)->toBeTrue()
        ->and($messages[1]->author->isCurrentBot)->toBeTrue()
        ->and($messages[2]->author->isCurrentBot)->toBeFalse();

    Http::assertSentCount(2);
});

it('keeps callback authorization authoritative after history identity resolution', function (): void {
    Http::fake([
        'slack.com/api/conversations.replies' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700.0', 'user' => 'USTALE', 'text' => 'old identity'],
        ]]),
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'USTALE', 'bot_id' => 'BSELF']),
    ]);

    iterator_to_array($this->driver->messages(new ThreadId('slack', 'C123', '1700.0')));
    $payload = payload('slack/channel_message');
    $payload['authorizations'][0]['user_id'] = 'UCURRENT';
    $payload['event']['user'] = 'USTALE';
    [$external] = iterator_to_array($this->driver->events($payload));
    $payload['event']['user'] = 'UCURRENT';
    [$current] = iterator_to_array($this->driver->events($payload));

    expect($external->author->isCurrentBot)->toBeFalse()
        ->and($current->author->isCurrentBot)->toBeTrue();

    Http::assertSentCount(2);
});

it('paginates Slack history from oldest to newest', function (): void {
    Http::fake(function ($request) {
        if (($request->data()['cursor'] ?? null) === 'next-page') {
            return Http::response(['ok' => true, 'messages' => [
                ['ts' => '1700.0', 'user' => 'U1', 'text' => 'oldest'],
            ]]);
        }

        return Http::response([
            'ok' => true,
            'messages' => [['ts' => '1700.1', 'user' => 'U2', 'text' => 'newest']],
            'response_metadata' => ['next_cursor' => 'next-page'],
        ]);
    });

    $threadId = new ThreadId('slack', 'C123');
    $messages = iterator_to_array($this->driver->messages($threadId));
    $allMessages = iterator_to_array($this->driver->allMessages($threadId));

    expect(array_column($messages, 'text'))->toBe(['newest', 'oldest'])
        ->and(array_column($allMessages, 'text'))->toBe(['oldest', 'newest']);

    Http::assertSentCount(5);
});

it('bounds Slack history requests to the requested limit', function (): void {
    Http::fake(fn () => Http::response([
        'ok' => true,
        'messages' => [
            ['ts' => '1700.2', 'user' => 'U2', 'text' => 'newest'],
            ['ts' => '1700.1', 'user' => 'U1', 'text' => 'older'],
        ],
        'response_metadata' => ['next_cursor' => 'next-page'],
    ]));

    $messages = iterator_to_array($this->driver->allMessages(new ThreadId('slack', 'C123'), 2));

    expect(array_column($messages, 'text'))->toBe(['older', 'newest'])
        ->and(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])->filter(fn ($request): bool => str_contains($request->url(), 'conversations.history')))->toHaveCount(1);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.history')
        && ($request->data()['limit'] ?? null) === 2);
});

it('keeps the newest thread replies when limiting oldest-first pages', function (): void {
    Http::fake(function ($request) {
        if (($request->data()['cursor'] ?? null) === 'next-page') {
            return Http::response(['ok' => true, 'messages' => [
                ['ts' => '1700.2', 'user' => 'U1', 'text' => 'newer'],
                ['ts' => '1700.3', 'user' => 'U1', 'text' => 'newest'],
            ]]);
        }

        return Http::response([
            'ok' => true,
            'messages' => [
                ['ts' => '1700.0', 'user' => 'U1', 'text' => 'oldest'],
                ['ts' => '1700.1', 'user' => 'U1', 'text' => 'older'],
            ],
            'response_metadata' => ['next_cursor' => 'next-page'],
        ]);
    });

    $threadId = new ThreadId('slack', 'C123', '1700.0');

    expect(array_column(iterator_to_array($this->driver->allMessages($threadId, 2)), 'text'))
        ->toBe(['newer', 'newest']);
});

it('stops paginating Slack channel history once the reader has enough messages', function (): void {
    $page = 0;

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.history' => function () use (&$page) {
            $page++;

            return Http::response([
                'ok' => true,
                'messages' => [['ts' => "1700.{$page}", 'user' => 'U1', 'text' => "page {$page}"]],
                'response_metadata' => ['next_cursor' => $page < 25 ? "cursor-{$page}" : ''],
            ]);
        },
    ]);

    $thread = new Thread(new ThreadId('slack', 'C123'), $this->driver, app(ConversationStore::class));

    $read = LazyCollection::make($thread->messages())->take(1)->pluck('text')->all();

    expect($read)->toBe(['page 1'])
        ->and($page)->toBe(1);
});
