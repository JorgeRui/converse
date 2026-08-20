<?php

declare(strict_types=1);

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\ChannelId;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.token', 'test-token');
    config()->set('converse.connections.telegram.username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('normalizes a private message into a direct message event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/message')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('Hello there')
        ->and($event->isDirectMessage)->toBeTrue()
        ->and($event->author->name)->toBe('Jane Doe')
        ->and($event->author->username)->toBe('janedoe')
        ->and($event->threadId->channel)->toBe('12345')
        ->and($event->id)->toBe('12345:55')
        ->and($event->eventId)->toBe('100001')
        ->and($event->sentAt?->getTimestamp())->toBe(1700000000);
});

it('detects messages that mention the configured bot username', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @converse_bot';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue();
});

it('matches Telegram mentions case-insensitively with a username boundary', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @CONVERSE_BOT and @converse_bot-dev';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention)->toBeTrue();

    $payload['message']['text'] = 'Hello @converse_bot-dev';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention)->toBeFalse();
});

it('normalizes a bot command into a command event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production')
        ->and($event->isDirectMessage)->toBeTrue();
});

it('normalizes bot commands in media captions', function (): void {
    $payload = payload('telegram/message');
    unset($payload['message']['text']);
    $payload['message']['caption'] = '/inspect photo';
    $payload['message']['caption_entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => 8]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('inspect')
        ->and($event->text)->toBe('photo');
});

it('leaves commands addressed to another bot as messages', function (): void {
    $payload = payload('telegram/command');
    $payload['message']['text'] = '/status@other_bot production';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text)->toBe('/status@other_bot production');
});

it('normalizes channel posts with their sender chat', function (): void {
    $payload = payload('telegram/message');
    $payload['channel_post'] = $payload['message'];
    $payload['channel_post']['chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
    $payload['channel_post']['sender_chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
    unset($payload['message'], $payload['channel_post']['from']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->threadId->channel)->toBe('-100123')
        ->and($event->author->id)->toBe('-100123')
        ->and($event->author->name)->toBe('News');
});

it('normalizes a callback query into an action and answers it', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->threadId->channel)->toBe('-1002001')
        ->and($event->messageId)->toBe('60')
        ->and($event->isDirectMessage)->toBeFalse();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'answerCallbackQuery')
        && $request['callback_query_id'] === '4382bfdwdsb323b2d9');
});

it('sends plain strings without a Telegram parse mode', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    $threadId = new ThreadId('telegram', '12345');

    $sent = $this->driver->send($threadId, 'Hello there.');

    expect($sent->id)->toBe('7');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'bottest-token/sendMessage')
        && $request['chat_id'] === '12345'
        && $request['text'] === 'Hello there.'
        && ! isset($request['parse_mode']));
});

it('opens a direct message thread without making an api request', function (): void {
    Http::fake();

    $thread = Converse::sendDirectMessage('telegram', '12345');

    expect($thread->threadId->channel)->toBe('12345')
        ->and($thread->threadId->thread)->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertNothingSent();
});

it('does not retry unrelated Telegram API errors as plain text', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response([
        'ok' => false,
        'description' => 'Too Many Requests: retry after 5',
    ], 429)]);

    expect(fn () => $this->driver->send(new ThreadId('telegram', '12345'), Card::make('Busy')))
        ->toThrow(RequestException::class);

    Http::assertSentCount(1);
});

it('falls back to plain text when Telegram rejects formatted content', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 8]]),
    ]);

    $sent = $this->driver->send(new ThreadId('telegram', '12345'), Markdown::make('broken **markdown**'));

    expect($sent->id)->toBe('8');

    Http::assertSent(fn ($request): bool => $request['text'] === 'broken *markdown*'
        && $request['parse_mode'] === 'MarkdownV2');
    Http::assertSent(fn ($request): bool => $request['text'] === 'broken **markdown**'
        && ! isset($request['parse_mode']));
});

it('renders cards as inline keyboards', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    $this->driver->send(
        new ThreadId('telegram', '12345'),
        Card::make('Hi')->children(Actions::make(Button::make('go')->label('Go'))),
    );

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage')
        && isset($request['reply_markup']['inline_keyboard'])
        && isset($request['rich_message']['html']));
});

it('falls back to regular Telegram cards when rich messages are unavailable', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => 'Bad Request: method not found'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 9]]),
    ]);

    $sent = $this->driver->send(
        new ThreadId('telegram', '12345'),
        Card::make('Hi')->children(Actions::make(Button::make('go')->label('Go'))),
    );

    expect($sent->id)->toBe('9');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage'));
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['text'] === '<b>Hi</b>'
        && $request['parse_mode'] === 'HTML'
        && isset($request['reply_markup']['inline_keyboard']));
});

it('edits Telegram cards as rich messages', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);
    $message = new SentMessage(new ThreadId('telegram', '12345'), '9');

    $this->driver->edit($message, Card::make('Resolved'));

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && $request['rich_message']['html'] === '<h1>Resolved</h1>'
        && $request['message_id'] === 9);
});

it('escapes dynamic Telegram card content', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

    $this->driver->send(
        new ThreadId('telegram', '12345'),
        Card::make('R&D <review>')->children(Fields::make(Field::make('Owner', 'Jane & John'))),
    );

    Http::assertSent(fn ($request): bool => $request['rich_message']['html'] === '<h1>R&amp;D &lt;review&gt;</h1><table bordered><tr><th>Owner</th><td>Jane &amp; John</td></tr></table>');
});

it('falls back from Telegram card HTML without exposing tags', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 11]]),
    ]);

    $this->driver->send(new ThreadId('telegram', '12345'), Card::make('Review')->children(Text::make('**Important**')));

    Http::assertSent(fn ($request): bool => isset($request['text'])
        && $request['text'] === "Review\n\nImportant"
        && ! isset($request['parse_mode']));
});

it('does not let raw Telegram cards override transport routing', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
    $card = Card::make('Safe')->raw('telegram', [
        'text' => 'Safe',
        'chat_id' => 'other',
        'message_thread_id' => 99,
    ]);

    $this->driver->send(new ThreadId('telegram', '12345'), $card);

    Http::assertSent(fn ($request): bool => $request['chat_id'] === '12345'
        && ! isset($request['message_thread_id']));
});

it('normalizes edited messages', function (): void {
    iterator_to_array($this->driver->events(payload('telegram/message')));
    $payload = payload('telegram/message');
    $payload['update_id'] = 100002;
    $payload['edited_message'] = $payload['message'];
    $payload['edited_message']['text'] = 'Hello again';
    $payload['edited_message']['edit_date'] = 1700000060;
    unset($payload['message']);

    [$edited] = iterator_to_array($this->driver->events($payload));

    expect($edited->id)->toBe('12345:55')
        ->and($edited->eventId)->toBe('100002')
        ->and($edited->text)->toBe('Hello again')
        ->and($edited->isEdited())->toBeTrue()
        ->and($edited->editedAt?->getTimestamp())->toBe(1700000060);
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

    expect($thread->messages())->toBe([])
        ->and($thread->allMessages())->toBe([]);
});

it('reacts with unicode emoji', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->driver->react(new SentMessage(new ThreadId('telegram', '99'), '5'), Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'setMessageReaction')
        && $request['reaction'] === [['type' => 'emoji', 'emoji' => '👍']]);
});

it('deletes messages and removes Telegram reactions', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    $message = new SentMessage(new ThreadId('telegram', '99'), '5');

    $this->driver->delete($message);
    $this->driver->removeReaction($message, Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'deleteMessage')
        && $request['chat_id'] === '99'
        && $request['message_id'] === 5);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'setMessageReaction')
        && $request['reaction'] === []);
});

it('opts in to reaction updates when polling, which Telegram excludes by default', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->driver->updates(0, 1);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'getUpdates')
        && in_array('message_reaction', $request['allowed_updates'], true));
});

it('includes channel posts when polling', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    $this->driver->updates(0, 1);

    Http::assertSent(fn ($request): bool => in_array('channel_post', $request['allowed_updates'], true));
});

it('sends typing activity to the active forum topic', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->driver->typing(new ThreadId('telegram', '-100123', '42'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sendChatAction')
        && $request['message_thread_id'] === 42);
});

it('emits added and removed reactions from a single update', function (): void {
    $events = iterator_to_array($this->driver->events([
        'update_id' => 42,
        'message_reaction' => [
            'chat' => ['id' => 123, 'type' => 'private'],
            'message_id' => 7,
            'user' => ['id' => 55],
            'old_reaction' => [['type' => 'emoji', 'emoji' => '👍']],
            'new_reaction' => [['type' => 'emoji', 'emoji' => '🎉']],
        ],
    ]));

    expect($events)->toHaveCount(2)
        ->and($events[0]->emoji)->toBe('🎉')
        ->and($events[0]->added)->toBeTrue()
        ->and($events[0]->messageId)->toBe('7')
        ->and($events[0]->isDirectMessage)->toBeTrue()
        ->and($events[0]->id)->not->toBe($events[1]->id)
        ->and($events[1]->emoji)->toBe('👍')
        ->and($events[1]->added)->toBeFalse()
        ->and($events[1]->isDirectMessage)->toBeTrue();
});

it('normalizes custom reactions from an anonymous actor chat', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'update_id' => 43,
        'message_reaction' => [
            'chat' => ['id' => -100123, 'type' => 'supergroup'],
            'message_id' => 8,
            'actor_chat' => ['id' => -100456, 'type' => 'channel', 'title' => 'Moderators'],
            'old_reaction' => [],
            'new_reaction' => [['type' => 'custom_emoji', 'custom_emoji_id' => 'custom-1']],
        ],
    ]));

    expect($event->emoji)->toBe('custom_emoji:custom-1')
        ->and($event->author->id)->toBe('-100456')
        ->and($event->author->name)->toBe('Moderators');
});

it('dispatches callback actions when Telegram acknowledgement fails', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'callback query is too old'], 400)]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund');
});

it('verifies the webhook secret with a timing-safe comparison', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram', 'webhook_secret' => 'shh'], app(ThreadCoordinator::class));

    $good = Request::create('/converse/demo', 'POST');
    $good->headers->set('X-Telegram-Bot-Api-Secret-Token', 'shh');

    expect($driver->verify($good))->toBeTrue()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});

it('rejects webhooks when no secret is configured', function (): void {
    $driver = new TelegramDriver(['name' => 'telegram'], app(ThreadCoordinator::class));

    expect($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
});

it('normalizes photo and document attachments on an incoming message', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['photo'] = [
        ['file_id' => 'small', 'file_size' => 100, 'width' => 90, 'height' => 60],
        ['file_id' => 'large', 'file_size' => 900, 'width' => 1280, 'height' => 720],
    ];
    $payload['message']['document'] = [
        'file_id' => 'doc-1',
        'file_name' => 'annual.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 4096,
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->attachments)->toHaveCount(2)
        ->and($event->attachments[0]->type)->toBe(AttachmentType::Image)
        ->and($event->attachments[0]->width)->toBe(1280)
        ->and($event->attachments[1]->type)->toBe(AttachmentType::File)
        ->and($event->attachments[1]->name)->toBe('annual.pdf')
        ->and($event->attachments[1]->size)->toBe(4096);
});

it('does not duplicate animations exposed as documents', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['animation'] = ['file_id' => 'animation-1', 'mime_type' => 'video/mp4'];
    $payload['message']['document'] = ['file_id' => 'animation-1', 'mime_type' => 'video/mp4'];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->attachments)->toHaveCount(1)
        ->and($event->attachments[0]->type)->toBe(AttachmentType::Video);
});

it('uploads an attachment as its own message', function (): void {
    Http::fake([
        'api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        'api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 2]]),
    ]);

    $sent = Converse::threadFor(new ThreadId('telegram', '12345'))->send('Here is the report.', [
        Attachment::fromContent('pdf-bytes', 'report.pdf'),
    ]);

    expect($sent->id)->toBe('1');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendDocument')
        && str_contains($request->body(), 'name="document"')
        && str_contains($request->body(), 'pdf-bytes'));
});

it('resolves a telegram file reference into a download url', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/1.pdf']])]);

    expect($this->driver->attachment('doc-1'))->toBe([
        'url' => 'https://api.telegram.org/file/bottest-token/documents/1.pdf',
        'headers' => [],
    ]);
});

it('rejects Telegram file responses without a file path', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    expect(fn () => $this->driver->attachment('missing'))
        ->toThrow(RuntimeException::class, 'did not include a file path');
});
