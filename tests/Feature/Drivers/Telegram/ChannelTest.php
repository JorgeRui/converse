<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('fetches chat information and counts members outside private chats', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(['ok' => true, 'result' => ['id' => -100, 'type' => 'supergroup', 'title' => 'Support']])
        ->push(['ok' => true, 'result' => 25])
        ->push(['ok' => true, 'result' => ['id' => 12345, 'type' => 'private', 'first_name' => 'Jane']]),
    ]);

    $group = $this->driver->channelInfo(new ChannelId('telegram', '-100'));
    $private = $this->driver->channelInfo(new ChannelId('telegram', '12345'));

    expect($group->name)->toBe('Support')
        ->and($group->isDirectMessage)->toBeFalse()
        ->and($group->memberCount)->toBe(25)
        ->and($private->name)->toBe('Jane')
        ->and($private->isDirectMessage)->toBeTrue()
        ->and($private->memberCount)->toBeNull();

    Http::assertSentCount(3);
});

it('renders Telegram mentions from usernames and falls back to inline links', function (): void {
    expect($this->driver->mention(new Author('1', username: 'jane')))->toBe('@jane')
        ->and($this->driver->mention(new Author('2', 'Jane [Doe]')))->toBe('[Jane \[Doe\]](tg://user?id=2)')
        ->and($this->driver->mention('3'))->toBe('[3](tg://user?id=3)');
});

it('does not support reading message history', function (): void {
    expect($this->driver)->not->toBeInstanceOf(SupportsHistory::class);

    $thread = Converse::threadFor(new ThreadId('telegram', '12345'));

    expect(iterator_to_array($thread->messages()))->toBeEmpty()
        ->and(iterator_to_array($thread->allMessages()))->toBeEmpty();
});
