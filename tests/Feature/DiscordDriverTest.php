<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ChannelId;
use Laravel\Converse\Command;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

function signedDiscordRequest(string $content, string $secretKey, string $timestamp = '1700000000'): Request
{
    $request = Request::create('/converse/demo', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $content);

    $request->headers->set('X-Signature-Timestamp', $timestamp);
    $request->headers->set('X-Signature-Ed25519', bin2hex(sodium_crypto_sign_detached($timestamp.$content, $secretKey)));

    return $request;
}

beforeEach(function (): void {
    $keypair = sodium_crypto_sign_keypair();

    $this->secretKey = sodium_crypto_sign_secretkey($keypair);

    config()->set('converse.connections.discord.bot_token', 'discord-token');
    config()->set('converse.connections.discord.application_id', 'app-1');
    config()->set('converse.connections.discord.public_key', bin2hex(sodium_crypto_sign_publickey($keypair)));

    $this->driver = Converse::connection('discord');
});

it('verifies Ed25519 signatures', function (): void {
    $content = (string) json_encode(payload('discord/command'));

    expect($this->driver->verify(signedDiscordRequest($content, $this->secretKey)))->toBeTrue();

    $tampered = signedDiscordRequest($content, $this->secretKey);
    $tampered->headers->set('X-Signature-Ed25519', bin2hex(str_repeat('a', 64)));

    expect($this->driver->verify($tampered))->toBeFalse();

    $garbage = signedDiscordRequest($content, $this->secretKey);
    $garbage->headers->set('X-Signature-Ed25519', 'not-hex');

    expect($this->driver->verify($garbage))->toBeFalse();
});

it('rejects requests missing their signature headers', function (): void {
    $content = (string) json_encode(payload('discord/command'));

    $unsigned = Request::create('/converse/demo', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

    $withoutSignature = signedDiscordRequest($content, $this->secretKey);
    $withoutSignature->headers->remove('X-Signature-Ed25519');

    $withoutTimestamp = signedDiscordRequest($content, $this->secretKey);
    $withoutTimestamp->headers->remove('X-Signature-Timestamp');

    expect($this->driver->verify($unsigned))->toBeFalse()
        ->and($this->driver->verify($withoutSignature))->toBeFalse()
        ->and($this->driver->verify($withoutTimestamp))->toBeFalse();
});

it('answers pings and defers interactions inline', function (): void {
    $ping = Request::create('/converse/demo', 'POST', ['type' => 1]);
    $command = Request::create('/converse/demo', 'POST', ['type' => 2]);
    $component = Request::create('/converse/demo', 'POST', ['type' => 3]);

    expect($this->driver->respond($ping)?->getContent())->toBe('{"type":1}')
        ->and($this->driver->respond($command)?->getContent())->toBe('{"type":5}')
        ->and($this->driver->respond($component)?->getContent())->toBe('{"type":6}');
});

it('normalizes slash command interactions', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('discord/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production')
        ->and($event->author->username)->toBe('jane')
        ->and($event->threadId->channel)->toBe('CH1');
});

it('normalizes nested slash command options', function (): void {
    $payload = payload('discord/command');
    $payload['data']['name'] = 'admin';
    $payload['data']['options'] = [[
        'type' => 2,
        'name' => 'users',
        'options' => [[
            'type' => 1,
            'name' => 'ban',
            'options' => [
                ['type' => 3, 'name' => 'target', 'value' => 'U1'],
                ['type' => 5, 'name' => 'notify', 'value' => false],
            ],
        ]],
    ]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->command)->toBe('admin')
        ->and($event->text)->toBe('users ban U1 false');
});

it('normalizes component interactions into actions', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('discord/component')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->messageId)->toBe('m1');
});

it('resolves a deferred command via the interaction follow-up webhook', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm2', 'channel_id' => 'CH1'])]);

    iterator_to_array($this->driver->events(payload('discord/command')));

    $threadId = new ThreadId('discord', 'CH1');

    $first = $this->driver->send($threadId, 'Deploy status: green');
    $second = $this->driver->send($threadId, 'Anything else?');

    expect($first->id)->toBe('m2');

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token/messages/@original'));

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages')
        && $request['content'] === 'Anything else?');
});

it('does not carry a deferred interaction token into the next event', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm4'])]);

    iterator_to_array($this->driver->events(payload('discord/command')));

    iterator_to_array($this->driver->events(payload('discord/component')));

    $this->driver->send(new ThreadId('discord', 'CH1'), 'Hello');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/CH1/messages'));

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'interaction-token'));
});

it('sends channel messages with the bot token', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);

    $sent = $this->driver->send(new ThreadId('discord', 'CH1'), 'Hello');

    expect($sent->id)->toBe('m3');

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bot discord-token')
        && str_contains($request->url(), 'channels/CH1/messages'));
});

it('clears obsolete Discord card content and actions when editing', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3');

    $this->driver->edit($message, 'Resolved');

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request['content'] === 'Resolved'
        && $request['embeds'] === []
        && $request['components'] === []);
});

it('keeps Components V2 enabled when editing a Discord card', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3', ['flags' => 32768]);

    $this->driver->edit($message, Card::make('Resolved'));

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request['flags'] === 32768
        && $request['embeds'] === []
        && $request['components'][0]['type'] === 17);
});

it('keeps plain edits inside existing Discord Components V2 messages', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm3'])]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3', ['flags' => 32768]);

    $this->driver->edit($message, 'Resolved');

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request['flags'] === 32768
        && $request['components'] === [['type' => 10, 'content' => 'Resolved']]);
});

it('deletes messages and removes Discord reactions', function (): void {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $message = new SentMessage(new ThreadId('discord', 'CH1'), 'm3');

    $this->driver->delete($message);
    $this->driver->removeReaction($message, Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/channels/CH1/messages/m3'));
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/channels/CH1/messages/m3/reactions/%F0%9F%91%8D/@me'));
});

it('normalizes Discord embed cards into readable history', function (): void {
    Http::fake(['discord.com/*' => Http::response([[
        'id' => 'm-card',
        'content' => '',
        'timestamp' => '2026-08-09T10:20:30.000000+00:00',
        'edited_timestamp' => '2026-08-09T10:21:30.000000+00:00',
        'author' => ['id' => 'app-1', 'username' => 'support', 'global_name' => 'Support Bot', 'bot' => true],
        'embeds' => [[
            'title' => 'Refund request',
            'description' => 'Review required',
            'fields' => [['name' => 'Customer', 'value' => 'Jane']],
        ]],
    ]])]);

    [$message] = iterator_to_array($this->driver->messages(new ThreadId('discord', 'CH1')));

    expect($message->text)->toBe("Refund request\n\nReview required\n\nCustomer: Jane")
        ->and($message->author->name)->toBe('Support Bot')
        ->and($message->author->isCurrentBot)->toBeTrue()
        ->and($message->sentAt?->format(DATE_ATOM))->toBe('2026-08-09T10:20:30+00:00')
        ->and($message->editedAt?->format(DATE_ATOM))->toBe('2026-08-09T10:21:30+00:00')
        ->and($message->isEdited())->toBeTrue();
});

it('normalizes Discord Components V2 cards into readable history', function (): void {
    Http::fake(['discord.com/*' => Http::response([[
        'id' => 'm-card',
        'content' => '',
        'author' => ['id' => 'app-1', 'bot' => true],
        'components' => [[
            'type' => 17,
            'components' => [
                ['type' => 10, 'content' => '# Refund request'],
                ['type' => 10, 'content' => "**Customer**\nJane"],
                ['type' => 1, 'components' => [['type' => 2, 'label' => 'Approve']]],
            ],
        ]],
    ]])]);

    [$message] = iterator_to_array($this->driver->messages(new ThreadId('discord', 'CH1')));

    expect($message->text)->toBe("# Refund request\n\n**Customer**\nJane");
});

it('paginates Discord history from oldest to newest', function (): void {
    $firstPage = collect(range(101, 2))
        ->map(fn (int $id): array => [
            'id' => (string) $id,
            'content' => "message {$id}",
            'author' => ['id' => 'U1'],
        ])
        ->all();

    Http::fake(fn ($request) => Http::response(($request->data()['before'] ?? null) === '2' ? [[
        'id' => '1',
        'content' => 'message 1',
        'author' => ['id' => 'U1'],
    ]] : $firstPage));

    $threadId = new ThreadId('discord', 'CH1');
    $messages = iterator_to_array($this->driver->messages($threadId));
    $allMessages = iterator_to_array($this->driver->allMessages($threadId));

    expect($messages)->toHaveCount(101)
        ->and($messages[0]->id)->toBe('101')
        ->and($messages[100]->id)->toBe('1')
        ->and($allMessages[0]->id)->toBe('1')
        ->and($allMessages[100]->id)->toBe('101');

    Http::assertSentCount(4);
});

it('fetches channel information and flags private channels', function (): void {
    Http::fake(['discord.com/*' => Http::sequence()
        ->push(['id' => 'CH1', 'name' => 'general', 'type' => 0, 'member_count' => 8])
        ->push(['id' => 'DM1', 'type' => 1]),
    ]);

    $channel = $this->driver->channelInfo(new ChannelId('discord', 'CH1'));
    $direct = $this->driver->channelInfo(new ChannelId('discord', 'DM1'));

    expect($channel->name)->toBe('general')
        ->and($channel->isDirectMessage)->toBeFalse()
        ->and($channel->memberCount)->toBe(8)
        ->and($direct->isDirectMessage)->toBeTrue()
        ->and($direct->name)->toBeNull()
        ->and($direct->memberCount)->toBeNull();
});

it('renders Discord user mentions', function (): void {
    expect($this->driver->mention('123'))->toBe('<@123>')
        ->and($this->driver->mention(new Author('456', username: 'jane')))->toBe('<@456>');
});

it('opens a direct message channel', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'DM1', 'type' => 1])]);

    $thread = Converse::sendDirectMessage('discord', 'U123');

    expect($thread->threadId->channel)->toBe('DM1')
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/users/@me/channels')
        && $request['recipient_id'] === 'U123');
});

it('does not resolve a channel interaction with a direct message', function (): void {
    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/users/@me/channels')) {
            return Http::response(['id' => 'DM1', 'type' => 1]);
        }

        return Http::response(['id' => 'm1']);
    });

    iterator_to_array($this->driver->events(payload('discord/command')));

    Converse::sendDirectMessage('discord', 'U123')->send('Private');
    $this->driver->send(new ThreadId('discord', 'CH1'), 'Public');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_contains($request->url(), 'channels/DM1/messages')
        && $request['content'] === 'Private');

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token/messages/@original')
        && $request['content'] === 'Public');
});

it('sends text and attachments in a single multipart message', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => '999'])]);

    $sent = Converse::threadFor(new ThreadId('discord', 'C1'))->send('Here is the report.', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    expect($sent->id)->toBe('999');

    Http::assertSent(fn ($request): bool => str_contains($request->body(), 'name="files[0]"')
        && str_contains($request->body(), 'pdf-bytes')
        && str_contains($request->body(), 'Here is the report.'));
});

it('exposes attachments inside Discord Components V2 cards', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => '999'])]);

    Converse::threadFor(new ThreadId('discord', 'C1'))->send(Card::make('Report'), [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    Http::assertSent(fn ($request): bool => str_contains($request->body(), 'attachment:\/\/report.pdf')
        && str_contains($request->body(), '"type":13'));
});

it('resolves a deferred command with a multipart attachment response', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => '999'])]);
    iterator_to_array($this->driver->events(payload('discord/command')));

    $this->driver->sendAttachments(new ThreadId('discord', 'CH1'), 'Report', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), 'webhooks/app-1/interaction-token/messages/@original')
        && str_contains($request->body(), 'pdf-bytes'));
});

it('reads the selected value from Discord select menu interactions', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('discord/select')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('deploy-strategy')
        ->and($event->value)->toBe('canary')
        ->and($event->messageId)->toBe('m9')
        ->and($event->author->username)->toBe('casey')
        ->and($event->threadId->channel)->toBe('CH9');
});

it('truncates content that exceeds the Discord message limit', function (): void {
    Http::fake(['discord.com/*' => Http::response(['id' => 'm5'])]);

    $this->driver->send(new ThreadId('discord', 'CH1'), str_repeat('a', 2500));
    $this->driver->send(new ThreadId('discord', 'CH1'), str_repeat('b', 2000));

    Http::assertSent(fn ($request): bool => $request['content'] === str_repeat('a', 1997).'...');
    Http::assertSent(fn ($request): bool => $request['content'] === str_repeat('b', 2000));
});

it('reads thread starter messages from the message they reference', function (): void {
    Http::fake(['discord.com/*' => Http::response([[
        'id' => 'starter-1',
        'type' => 21,
        'content' => '',
        'author' => ['id' => 'system', 'username' => 'system', 'bot' => true],
        'referenced_message' => [
            'id' => 'parent-1',
            'type' => 0,
            'content' => 'Ship the release notes',
            'author' => ['id' => 'u9', 'username' => 'casey', 'global_name' => 'Casey'],
        ],
    ]])]);

    [$message] = iterator_to_array($this->driver->messages(new ThreadId('discord', 'CH9')));

    expect($message->id)->toBe('parent-1')
        ->and($message->text)->toBe('Ship the release notes')
        ->and($message->author->username)->toBe('casey');
});

it('normalizes Gateway messages into mention events', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('discord/gateway_message')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('hey <@app-1> ship it')
        ->and($event->isMention)->toBeTrue()
        ->and($event->isDirectMessage)->toBeFalse()
        ->and($event->id)->toBe('g-1')
        ->and($event->author->username)->toBe('casey')
        ->and($event->threadId->channel)->toBe('CH9');
});

it('hydrates partial Gateway message updates and uses their delivery id', function (): void {
    Http::fake(['discord.com/api/v10/channels/CH9/messages/g-1' => Http::response([
        'id' => 'g-1',
        'channel_id' => 'CH9',
        'guild_id' => 'G1',
        'content' => 'edited content',
        'author' => ['id' => 'U9', 'username' => 'casey'],
        'mentions' => [],
        'timestamp' => '2026-08-09T10:20:30+00:00',
        'edited_timestamp' => '2026-08-09T10:21:30+00:00',
    ])]);
    $payload = ['op' => 0, 's' => 44, 't' => 'MESSAGE_UPDATE', 'd' => [
        'id' => 'g-1',
        'channel_id' => 'CH9',
    ]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->text)->toBe('edited content')
        ->and($event->author->id)->toBe('U9')
        ->and($event->eventId)->toBe('44')
        ->and($event->deduplicationId())->toBe('44');
});

it('ignores Gateway message updates that cannot be hydrated', function (int $status): void {
    Http::fake(['discord.com/*' => Http::response([], $status)]);
    $payload = ['op' => 0, 's' => 44, 't' => 'MESSAGE_UPDATE', 'd' => [
        'id' => 'missing',
        'channel_id' => 'CH9',
    ]];

    expect(iterator_to_array($this->driver->events($payload)))->toBe([]);
})->with([403, 404]);

it('treats Gateway messages without a guild as direct messages', function (): void {
    $payload = payload('discord/gateway_message');
    unset($payload['d']['guild_id'], $payload['d']['mentions']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isDirectMessage)->toBeTrue()
        ->and($event->isMention)->toBeFalse();
});

it('ignores Gateway events the bot caused itself', function (): void {
    $message = payload('discord/gateway_message');
    $message['d']['author']['id'] = 'app-1';

    $reaction = payload('discord/gateway_reaction');
    $reaction['d']['user_id'] = 'app-1';
    $reaction['d']['member']['user']['id'] = 'app-1';

    expect(iterator_to_array($this->driver->events($message)))->toBe([])
        ->and(iterator_to_array($this->driver->events($reaction)))->toBe([]);
});

it('normalizes Gateway reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('discord/gateway_reaction')));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji)->toBe('🚀')
        ->and($event->is(Emoji::Rocket))->toBeTrue()
        ->and($event->added)->toBeTrue()
        ->and($event->messageId)->toBe('g-1')
        ->and($event->author->username)->toBe('casey')
        ->and($event->threadId->channel)->toBe('CH9');
});

it('normalizes removed Gateway reactions', function (): void {
    $payload = payload('discord/gateway_reaction');
    $payload['t'] = 'MESSAGE_REACTION_REMOVE';
    $payload['s']++;

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->added)->toBeFalse()
        ->and($event->id)->not->toBe(
            iterator_to_array($this->driver->events(payload('discord/gateway_reaction')))[0]->id,
        );
});
