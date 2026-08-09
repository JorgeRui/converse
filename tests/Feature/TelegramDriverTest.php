<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\AttachmentType;
use Laravel\Converse\Author;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\State\ThreadStore;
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
        ->and($event->id)->toBe('100001');
});

it('detects messages that mention the configured bot username', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @converse_bot';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention)->toBeTrue();
});

it('normalizes a bot command into a command event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command)->toBe('status')
        ->and($event->text)->toBe('production');
});

it('normalizes a callback query into an action and answers it', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId)->toBe('approve-refund')
        ->and($event->value)->toBe('1042')
        ->and($event->threadId->channel)->toBe('-1002001')
        ->and($event->messageId)->toBe('60');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'answerCallbackQuery')
        && $request['callback_query_id'] === '4382bfdwdsb323b2d9');
});

it('sends messages with Markdown and records them in history', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    $threadId = new ThreadId('telegram', '12345');

    $sent = $this->driver->send($threadId, 'Hello **you**');

    expect($sent->id)->toBe('7');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'bottest-token/sendMessage')
        && $request['chat_id'] === '12345'
        && $request['text'] === 'Hello **you**'
        && $request['parse_mode'] === 'Markdown');

    $history = iterator_to_array($this->driver->messages($threadId));

    expect($history)->toHaveCount(1)
        ->and($history[0]->author->isBot)->toBeTrue();
});

it('opens a direct message thread without making an api request', function (): void {
    Http::fake();

    $thread = Converse::sendDirectMessage('telegram', '12345');

    expect($thread->threadId->channel)->toBe('12345')
        ->and($thread->threadId->thread)->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertNothingSent();
});

it('falls back to plain text when Telegram rejects the Markdown', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 8]]),
    ]);

    $sent = $this->driver->send(new ThreadId('telegram', '12345'), 'broken **markdown');

    expect($sent->id)->toBe('8');
});

it('renders cards as inline keyboards', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    $this->driver->send(
        new ThreadId('telegram', '12345'),
        Card::make('Hi')->actions(Button::make('go')->label('Go')),
    );

    Http::assertSent(fn ($request): bool => isset($request['reply_markup']['inline_keyboard'])
        && $request['parse_mode'] === 'HTML');
});

it('escapes dynamic Telegram card content', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

    $this->driver->send(
        new ThreadId('telegram', '12345'),
        Card::make('R&D <review>')->fields(['Owner' => 'Jane & John']),
    );

    Http::assertSent(fn ($request): bool => $request['text'] === "<b>R&amp;D &lt;review&gt;</b>\n\n<b>Owner</b>\nJane &amp; John");
});

it('falls back from Telegram card HTML without exposing tags', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 11]]),
    ]);

    $this->driver->send(new ThreadId('telegram', '12345'), Card::make('Review')->text('**Important**'));

    Http::assertSent(fn ($request): bool => $request['text'] === "Review\n\nImportant"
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

it('accumulates inbound messages into cache-backed history', function (): void {
    iterator_to_array($this->driver->events(payload('telegram/message')));

    $threadId = new ThreadId('telegram', '12345');

    expect(iterator_to_array($this->driver->messages($threadId)))->toHaveCount(1);
});

it('fetches chat information and counts members outside private chats', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(['ok' => true, 'result' => ['id' => -100, 'type' => 'supergroup', 'title' => 'Support']])
        ->push(['ok' => true, 'result' => 25])
        ->push(['ok' => true, 'result' => ['id' => 12345, 'type' => 'private', 'first_name' => 'Jane']]),
    ]);

    $group = $this->driver->channelInfo(new ThreadId('telegram', '-100'));
    $private = $this->driver->channelInfo(new ThreadId('telegram', '12345'));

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

it('reads cached history in both directions', function (): void {
    $threadId = new ThreadId('telegram', '12345');
    $store = app(ThreadStore::class);
    $store->pushHistory($threadId, ['id' => '1', 'text' => 'oldest', 'author' => 'U1', 'is_bot' => false]);
    $store->pushHistory($threadId, ['id' => '2', 'text' => 'newest', 'author' => 'U1', 'is_bot' => false]);

    expect(array_column(iterator_to_array($this->driver->messages($threadId)), 'text'))
        ->toBe(['newest', 'oldest'])
        ->and(array_column(iterator_to_array($this->driver->allMessages($threadId)), 'text'))
        ->toBe(['oldest', 'newest']);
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
        ->and($events[1]->emoji)->toBe('👍')
        ->and($events[1]->added)->toBeFalse();
});

it('verifies the webhook secret with a timing-safe comparison', function (): void {
    $driver = new TelegramDriver(
        ['name' => 'telegram', 'webhook_secret' => 'shh'],
        app(ThreadStore::class),
    );

    $good = Request::create('/converse/demo', 'POST');
    $good->headers->set('X-Telegram-Bot-Api-Secret-Token', 'shh');

    expect($driver->verify($good))->toBeTrue()
        ->and($driver->verify(Request::create('/converse/demo', 'POST')))->toBeFalse();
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

it('uploads an attachment as its own message', function (): void {
    Http::fake([
        'api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        'api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 2]]),
    ]);

    $sent = Converse::thread('telegram', '12345')->send('Here is the report.', [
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
