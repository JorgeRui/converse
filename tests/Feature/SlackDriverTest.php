<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.signing_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

function signedSlackRequest(string $content, ?string $secret = 'secret', ?int $timestamp = null): Request
{
    $timestamp ??= time();

    $request = Request::create('/converse/demo', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $content);

    $request->headers->set('X-Slack-Request-Timestamp', (string) $timestamp);
    $request->headers->set('X-Slack-Signature', 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", (string) $secret));

    return $request;
}

it('verifies v0 signatures and rejects stale timestamps', function (): void {
    $content = (string) json_encode(payload('slack/app_mention'));

    expect($this->driver->verify(signedSlackRequest($content)))->toBeTrue()
        ->and($this->driver->verify(signedSlackRequest($content, 'wrong-secret')))->toBeFalse()
        ->and($this->driver->verify(signedSlackRequest($content, timestamp: time() - 301)))->toBeFalse();
});

it('rejects requests missing their signature headers', function (): void {
    $content = (string) json_encode(payload('slack/app_mention'));

    $unsigned = Request::create('/converse/demo', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

    $withoutSignature = signedSlackRequest($content);
    $withoutSignature->headers->remove('X-Slack-Signature');

    $withoutTimestamp = signedSlackRequest($content);
    $withoutTimestamp->headers->remove('X-Slack-Request-Timestamp');

    expect($this->driver->verify($unsigned))->toBeFalse()
        ->and($this->driver->verify($withoutSignature))->toBeFalse()
        ->and($this->driver->verify($withoutTimestamp))->toBeFalse();
});

it('rejects requests when the signing secret is not configured', function (): void {
    $driver = new SlackDriver(['name' => 'slack', 'bot_token' => 'xoxb-test']);

    expect($driver->verify(signedSlackRequest('{}', '')))->toBeFalse();
});

it('answers the url_verification challenge inline', function (): void {
    $request = Request::create('/converse/demo', 'POST', [
        'type' => 'url_verification',
        'challenge' => 'ch4113ng3',
    ]);

    expect($this->driver->respond($request)?->getContent())->toBe('{"challenge":"ch4113ng3"}');
});

it('normalizes an app_mention into a mention message threaded on the mention', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/app_mention')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue()
        ->and($event->threadId->channel)->toBe('C123')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('1700000000.000100')
        ->and($event->eventId)->toBe('Ev0001')
        ->and($event->sentAt?->getTimestamp())->toBe(1700000000);
});

it('distinguishes the current Slack bot from other bots', function (): void {
    Http::fake(['slack.com/api/auth.test' => Http::response(['ok' => true, 'bot_id' => 'BSELF'])]);
    $payload = payload('slack/channel_message');
    unset($payload['event']['user']);
    $payload['event']['subtype'] = 'bot_message';
    $payload['event']['bot_id'] = 'BOTHER';

    [$external] = iterator_to_array($this->driver->events($payload));

    $payload['event']['bot_id'] = 'BSELF';
    [$self] = iterator_to_array($this->driver->events($payload));

    expect($external->author->isBot)->toBeTrue()
        ->and($external->author->isCurrentBot)->toBeFalse()
        ->and($self->author->isCurrentBot)->toBeTrue();

    Http::assertSentCount(1);
});

it('normalizes an im message into a direct message', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/direct_message')));

    expect($event->isDirectMessage)->toBeTrue()
        ->and($event->isMention)->toBeFalse();
});

it('normalizes channel message mentions when app_mention is not subscribed', function (): void {
    $payload = payload('slack/channel_message');

    $payload['event']['text'] = '<@UBOT> deploy api';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention)->toBeTrue();
});

it('normalizes plain channel messages for subscribed and pattern routing', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/channel_message')));

    expect($event->text)->toBe('deploy api to production')
        ->and($event->isMention)->toBeFalse()
        ->and($event->threadId->thread)->toBe('1700000000.000100');
});

it('normalizes block_actions interactivity payloads into actions', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->messageId)->toBe('1700000000.000400')
        ->and($event->id)->toBe('1700000001.000000')
        ->and($event->author->id)->toBe('U123');
});

it('resolves interactivity from the container when the payload has no message', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions_container'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('deploy-strategy')
        ->and($event->value)->toBe('canary')
        ->and($event->messageId)->toBe('1700000000.000600')
        ->and($event->threadId->channel)->toBe('C777')
        ->and($event->threadId->thread)->toBe('1700000000.000500')
        ->and($event->author->username)->toBe('casey');
});

it('ignores Slack system message subtypes', function (): void {
    $subtypes = ['channel_join', 'channel_topic', 'group_leave', 'message_replied', 'tombstone'];

    foreach ($subtypes as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;
        $payload['event']['text'] = '<@U123> has joined the channel';

        expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
    }
});

it('keeps content carrying message subtypes', function (): void {
    foreach (['file_share', 'thread_broadcast', 'me_message', 'bot_message'] as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;

        expect(iterator_to_array($this->driver->events($payload)))->toHaveCount(1);
    }
});

it('normalizes the Chat SDK Slack message update fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_changed')));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message->text)->toBe('deploy web to production')
        ->and($event->message->id)->toBe('1700000000.000300')
        ->and($event->message->eventId)->toBe('Ev0004')
        ->and($event->message->editedAt?->getTimestamp())->toBe(1700000060)
        ->and($event->previous?->text)->toBe('deploy api to production')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('Ev0004');
});

it('normalizes the Chat SDK Slack message deletion fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_deleted')));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId)->toBe('1700000000.000300')
        ->and($event->previous?->text)->toBe('deploy web to production')
        ->and($event->deletedAt?->getTimestamp())->toBe(1700000070)
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->id)->toBe('Ev0005');
});

it('ignores malformed Slack message lifecycle events', function (string $fixture, array $forget): void {
    $payload = payload($fixture);

    foreach ($forget as $key) {
        data_forget($payload, $key);
    }

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
})->with([
    'updated message without content' => ['slack/message_changed', ['event.message']],
    'updated message without identity' => ['slack/message_changed', ['event.message.ts']],
    'deleted message without identity' => ['slack/message_deleted', ['event.deleted_ts', 'event.previous_message.ts']],
    'lifecycle event without channel' => ['slack/message_deleted', ['event.channel']],
]);

it('normalizes slash commands', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/slash_command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production')
        ->and($event->id)->toBe('13345224609.738474920.8088930838d88f008e1');
});

it('normalizes reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji)->toBe('thumbsup')
        ->and($event->messageId)->toBe('1700000000.000100')
        ->and($event->threadId->channel)->toBe('C123')
        ->and($event->threadId->thread)->toBe('1700000000.000100')
        ->and($event->added)->toBeTrue();
});

it('leaves a reaction at the channel root when the item carries no timestamp', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event->threadId->thread)->toBeNull()
        ->and($event->messageId)->toBeNull();
});

it('normalizes removed reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_removed',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji)->toBe('thumbsup')
        ->and($event->added)->toBeFalse();
});

it('posts messages into the thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    $sent = $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), 'Hello');

    expect($sent->id)->toBe('1700.1');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage')
        && $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['text'] === 'Hello');
});

it('opens a direct message thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']])]);

    $thread = Converse::sendDirectMessage('slack', new Author('U123'));

    expect($thread->threadId->channel)->toBe('D123')
        ->and($thread->threadId->thread)->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/conversations.open')
        && $request['users'] === 'U123');
});

it('posts cards as Block Kit with a fallback text', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);

    $this->driver->send(
        new ThreadId('slack', 'C123'),
        Card::make('Hi')->children(Actions::make(Button::make('go')->label('Go'))),
    );

    Http::assertSent(fn ($request): bool => isset($request['blocks']) && $request['text'] === 'Hi');
});

it('does not let raw Slack cards override transport routing', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.2'])]);
    $card = Card::make('Safe')->raw('slack', [
        'channel' => 'C-OTHER',
        'thread_ts' => 'other-thread',
        'blocks' => [['type' => 'divider']],
    ]);

    $this->driver->send(new ThreadId('slack', 'C123', '1700.0'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && $request['thread_ts'] === '1700.0');

    $this->driver->send(new ThreadId('slack', 'C123'), $card);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C123'
        && ! isset($request['thread_ts']));
});

it('reacts with Slack shortcodes', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->react(new SentMessage(new ThreadId('slack', 'C123'), '1700.0'), Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.add')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('deletes messages and removes Slack reactions', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $message = new SentMessage(new ThreadId('slack', 'C123'), '1700.0');

    $this->driver->delete($message);
    $this->driver->removeReaction($message, Emoji::Party);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.delete')
        && $request['channel'] === 'C123'
        && $request['ts'] === '1700.0');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'reactions.remove')
        && $request['timestamp'] === '1700.0'
        && $request['name'] === 'tada');
});

it('sets an assistant status while typing in a thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    $this->driver->typing(new ThreadId('slack', 'C123', '1700.0'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'assistant.threads.setStatus')
        && $request['channel_id'] === 'C123'
        && $request['thread_ts'] === '1700.0'
        && $request['status'] === 'is thinking...');
});

it('does not set an assistant status without a thread', function (): void {
    Http::fake();

    $this->driver->typing(new ThreadId('slack', 'C123'));

    Http::assertNothingSent();
});

it('throws when Slack reports an API error', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);

    $this->driver->send(new ThreadId('slack', 'nope'), 'Hello');
})->throws(RuntimeException::class, 'channel_not_found');

it('streams natively via chat.startStream when available', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.3'])]);

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.3');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.startStream')
        && $request['channel'] === 'D123'
        && $request['thread_ts'] === '1700.0');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.appendStream') && $request['markdown_text'] === 'Hel');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
});

it('skips native streaming where Slack requires recipient context', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.5'])]);

    $this->driver->stream(new ThreadId('slack', 'C123', '1700.0'), ['Hello']);
    $this->driver->stream(new ThreadId('slack', 'D123'), ['Hello']);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.startStream'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
});

it('falls back to throttled edits when native streaming is unavailable', function (): void {
    config()->set('converse.streaming.interval', 0);

    Http::fake([
        'slack.com/api/chat.startStream' => Http::response(['ok' => false, 'error' => 'method_not_supported']),
        'slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.4']),
    ]);

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), ['Hel', 'lo']);

    expect($sent->id)->toBe('1700.4');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update') && $request['text'] === 'Hello');
});

it('falls back before consuming deltas when Slack does not acquire a stream', function (): void {
    config()->set('converse.streaming.interval', 0);
    $consumed = 0;
    $deltas = (function () use (&$consumed): iterable {
        $consumed++;
        yield 'Hello';
    })();

    Http::fake(function ($request) use (&$consumed) {
        if (str_ends_with($request->url(), '/chat.startStream')) {
            expect($consumed)->toBe(0);

            return Http::response(['ok' => true]);
        }

        return Http::response(['ok' => true, 'ts' => '1700.4']);
    });

    $sent = $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);

    expect($sent->id)->toBe('1700.4')
        ->and($consumed)->toBe(1);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.appendStream'));
});

it('stops an acquired stream and preserves append failures without replaying deltas', function (): void {
    config()->set('converse.streaming.interval', 0);
    $consumed = 0;
    $deltas = (function () use (&$consumed): iterable {
        $consumed++;
        yield 'Hello';
        $consumed++;
        yield ' again';
    })();

    Http::fake(function ($request) {
        return match (true) {
            str_ends_with($request->url(), '/chat.startStream') => Http::response(['ok' => true, 'ts' => '1700.3']),
            str_ends_with($request->url(), '/chat.appendStream') => Http::response(['ok' => false, 'error' => 'append_failed']),
            default => Http::response(['ok' => false, 'error' => 'cleanup_failed']),
        };
    });

    try {
        $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);
        test()->fail('Expected native streaming to fail.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('append_failed')
            ->and($consumed)->toBe(1);
    }

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'chat.postMessage'));
});

it('stops an acquired stream and preserves generator failures', function (): void {
    config()->set('converse.streaming.interval', 60_000);
    $deltas = (function (): iterable {
        yield 'Hello';

        throw new RuntimeException('generator_failed');
    })();

    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/chat.startStream')) {
            return Http::response(['ok' => true, 'ts' => '1700.3']);
        }

        return Http::response(['ok' => false, 'error' => 'cleanup_failed']);
    });

    try {
        $this->driver->stream(new ThreadId('slack', 'D123', '1700.0'), $deltas);
        test()->fail('Expected the delta generator to fail.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('generator_failed');
    }

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.stopStream'));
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

it('fetches channel information including the member count', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => [
        'id' => 'C123',
        'name' => 'general',
        'is_im' => false,
        'num_members' => 42,
    ]])]);

    $info = $this->driver->channelInfo(new ChannelId('slack', 'C123'));

    expect($info->name)->toBe('general')
        ->and($info->isDirectMessage)->toBeFalse()
        ->and($info->memberCount)->toBe(42);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.info')
        && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
        && $request['channel'] === 'C123'
        && $request['include_num_members'] === true);
});

it('renders Slack user mentions', function (): void {
    expect($this->driver->mention('U123'))->toBe('<@U123>')
        ->and($this->driver->mention(new Author('U456', 'Jane')))->toBe('<@U456>');
});

it('normalizes uploaded files into attachments', function (): void {
    $payload = payload('slack/channel_message');
    $payload['event']['files'] = [[
        'id' => 'F1',
        'name' => 'diagram.png',
        'mimetype' => 'image/png',
        'size' => 2048,
        'original_w' => 800,
        'original_h' => 600,
        'url_private' => 'https://files.slack.com/f/F1/diagram.png',
    ]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->attachments)->toHaveCount(1)
        ->and($event->attachments[0]->type)->toBe(AttachmentType::Image)
        ->and($event->attachments[0]->name)->toBe('diagram.png')
        ->and($event->attachments[0]->size)->toBe(2048)
        ->and($event->attachments[0]->height)->toBe(600);
});

it('authorizes private file downloads with the bot token', function (): void {
    expect($this->driver->attachment('https://files.slack.com/f/F1/diagram.png'))->toBe([
        'url' => 'https://files.slack.com/f/F1/diagram.png',
        'headers' => ['Authorization' => 'Bearer xoxb-test'],
    ]);
});

it('uploads attachments through the external upload flow', function (): void {
    Http::fake([
        'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/1', 'file_id' => 'F9']),
        'files.slack.com/upload/*' => Http::response('ok'),
        'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [[
            'id' => 'F9',
            'shares' => ['public' => ['C1' => [['ts' => '1700.9']]]],
        ]]]),
    ]);

    $sent = Converse::threadFor(new ThreadId('slack', 'C1'))->send('Here is the report.', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    expect($sent->id)->toBe('1700.9');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), 'files.completeUploadExternal')
        && $request['initial_comment'] === 'Here is the report.'
        && $request['files'] === '[{"id":"F9","title":"report.pdf"}]');
});
