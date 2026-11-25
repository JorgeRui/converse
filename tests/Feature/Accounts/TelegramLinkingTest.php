<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Accounts\RequireLinkedAccount;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Tests\Fixtures\AppAccount;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\MessageHandler;

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function telegramUpdate(array $message): array
{
    $payload = payload('telegram/message');
    $payload['message'] = array_replace_recursive($payload['message'], $message);

    return $payload;
}

function telegramIncoming(array $payload): void
{
    foreach (Converse::connection('telegram')->events($payload) as $event) {
        Converse::incoming('support', $event);
    }
}

/**
 * @return array<int, array<string, mixed>>
 */
function telegramSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $exchange): ClientRequest => $exchange[0])
        ->filter(fn (ClientRequest $request): bool => preg_match('#/send(Rich)?Message$#', $request->url()) === 1)
        ->map(fn (ClientRequest $request): array => $request->data())
        ->values()
        ->all();
}

beforeEach(function (): void {
    AppAccount::createTable();

    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->handled = collect();
    MessageHandler::$callback = fn (Message $message) => $this->handled->push($message->text());

    $this->account = AppAccount::query()->create(['name' => 'Taylor']);
});

it('sends the link by direct message when the user writes in a group', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    telegramIncoming(telegramUpdate(['chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => '@converse_bot hello']));

    $sent = telegramSent();

    expect($this->handled)->toBeEmpty()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['chat_id'])->toBe('12345')
        ->and(json_encode($sent[0], JSON_UNESCAPED_SLASHES))->toContain('/converse/accounts/link/');
});

it('asks for a direct message when the bot cannot message the user privately', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(['ok' => false, 'error_code' => 403, 'description' => "Forbidden: bot can't initiate conversation with a user"], 403)
        ->push(['ok' => true, 'result' => ['message_id' => 8]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    telegramIncoming(telegramUpdate(['chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => '@converse_bot hello']));

    $sent = telegramSent();

    expect($sent)->toHaveCount(2)
        ->and($sent[1]['chat_id'])->toBe('-1001')
        ->and($sent[1]['text'])->toContain('Send me a direct message')
        ->and(json_encode($sent[1], JSON_UNESCAPED_SLASHES))->not->toContain('/converse/accounts/link/');
});

it('asks a group for a direct message only once per user', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(['ok' => false, 'error_code' => 403, 'description' => "Forbidden: bot can't initiate conversation with a user"], 403)
        ->push(['ok' => true, 'result' => ['message_id' => 8]])
        ->push(['ok' => false, 'error_code' => 403, 'description' => "Forbidden: bot can't initiate conversation with a user"], 403)
        ->push(['ok' => true, 'result' => ['message_id' => 9]])
        ->push(['ok' => false, 'error_code' => 403, 'description' => "Forbidden: bot can't initiate conversation with a user"], 403)
        ->push(['ok' => true, 'result' => ['message_id' => 10]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    foreach ([501, 502, 503] as $id) {
        telegramIncoming(telegramUpdate(['message_id' => $id, 'chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => "@converse_bot hello {$id}"]));
    }

    $public = collect(telegramSent())->filter(fn (array $sent): bool => $sent['chat_id'] === '-1001');

    expect($public)->toHaveCount(1)
        ->and($public->sole()['text'])->toContain('Send me a direct message');
});

it('links an account from a deep link code the app created', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    $code = Converse::linkCode($this->account, 'telegram');

    expect($code->url())->toBe("https://t.me/converse_bot?start={$code->code()}")
        ->and($code->connection())->toBe('telegram')
        ->and($code->expiresAt()->isFuture())->toBeTrue();

    telegramIncoming(telegramUpdate([
        'text' => "/start {$code->code()}",
        'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
    ]));

    expect(LinkedAccount::query()->sole()->only(['connection', 'external_id']))->toBe(['connection' => 'telegram', 'external_id' => '12345'])
        ->and(telegramSent()[0]['text'])->toContain('Your account is connected')
        ->and($this->handled)->toBeEmpty();

    telegramIncoming(telegramUpdate(['message_id' => 60, 'text' => 'hello again']));

    expect($this->handled->all())->toBe(['hello again']);
});

it('redeems a code even when the bot does not require linked accounts', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');

    telegramIncoming(telegramUpdate(['text' => $code->code()]));

    expect(Converse::linkedAccount('telegram', '12345')?->is($this->account))->toBeTrue()
        ->and($this->handled)->toBeEmpty();
});

it('accepts each code once', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');

    telegramIncoming(telegramUpdate(['text' => $code->code()]));
    telegramIncoming(telegramUpdate(['message_id' => 61, 'from' => ['id' => 999], 'chat' => ['id' => 999], 'text' => $code->code()]));

    expect(LinkedAccount::query()->pluck('external_id')->all())->toBe(['12345'])
        ->and(telegramSent()[1]['text'])->toContain('invalid or has expired');
});

it('burns a code posted outside a direct message', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');

    telegramIncoming(telegramUpdate(['chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => "@converse_bot my code is {$code->code()}"]));

    expect(LinkedAccount::query()->count())->toBe(0)
        ->and($this->handled)->toHaveCount(1);

    telegramIncoming(telegramUpdate(['message_id' => 62, 'from' => ['id' => 999], 'chat' => ['id' => 999], 'text' => $code->code()]));

    expect(LinkedAccount::query()->count())->toBe(0)
        ->and(collect(telegramSent())->last()['text'])->toContain('invalid or has expired');
});

it('tells a linked user their account is connected when a code is sent again', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');

    telegramIncoming(telegramUpdate(['text' => $code->code()]));
    telegramIncoming(telegramUpdate(['message_id' => 63, 'text' => $code->code()]));

    expect(LinkedAccount::query()->count())->toBe(1)
        ->and(telegramSent()[1]['text'])->toContain('Your account is connected');
});

it('tells a linked user that an unknown code is invalid', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');
    Converse::linkAccount('telegram', '12345', $this->account);

    telegramIncoming(telegramUpdate(['text' => 'link-'.str_repeat('a', 24)]));

    expect(telegramSent()[0]['text'])->toContain('invalid or has expired');
});

it('burns a code posted in a group the bot is not addressed in', function (string $update): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', DirectMessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');
    $payload = telegramUpdate(['chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => "my code is {$code->code()}"]);

    telegramIncoming($update === 'message' ? $payload : [$update => [...$payload['message'], 'edit_date' => 1700000100], 'update_id' => 2]);
    telegramIncoming(telegramUpdate(['message_id' => 64, 'from' => ['id' => 999], 'chat' => ['id' => 999], 'text' => $code->code()]));

    expect(LinkedAccount::query()->count())->toBe(0)
        ->and(collect(telegramSent())->last()['text'])->toContain('invalid or has expired');
})->with(['message', 'edited_message']);

it('does not offer a link to a channel post forwarded into its discussion group', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    telegramIncoming(telegramUpdate([
        'from' => ['id' => 777000, 'is_bot' => false, 'first_name' => 'Telegram'],
        'sender_chat' => ['id' => -100123, 'type' => 'channel', 'title' => 'News'],
        'chat' => ['id' => -1001, 'type' => 'supergroup', 'title' => 'Discussion'],
        'is_automatic_forward' => true,
    ]));

    expect($this->handled)->toBeEmpty()
        ->and(telegramSent())->toBeEmpty();
});

it('confirms by direct message and answers the held group message', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);
    Converse::linkAccountView(fn (): string => 'confirm');

    telegramIncoming(telegramUpdate(['chat' => ['id' => -1001, 'type' => 'group', 'title' => 'Team'], 'text' => '@converse_bot hello']));

    $token = Str::match('#/converse/accounts/link/([A-Za-z0-9]+)#', (string) json_encode(telegramSent()[0], JSON_UNESCAPED_SLASHES));

    $this->actingAs($this->account)->post("/converse/accounts/link/{$token}")->assertRedirect('/');

    expect(telegramSent()[1])->toMatchArray(['chat_id' => '12345', 'text' => 'Your account is connected.'])
        ->and($this->handled->all())->toBe(['@converse_bot hello']);
});

it('does not offer a link to a channel post', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    $payload = telegramUpdate(['chat' => ['id' => -100123, 'type' => 'channel', 'title' => 'News'], 'sender_chat' => ['id' => -100123, 'type' => 'channel', 'title' => 'News']]);
    $payload['channel_post'] = $payload['message'];
    unset($payload['message'], $payload['channel_post']['from']);

    telegramIncoming($payload);

    expect($this->handled)->toBeEmpty()
        ->and(telegramSent())->toBeEmpty();
});

it('reports a code as expired once its account is gone', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $code = Converse::linkCode($this->account, 'telegram');
    $this->account->delete();

    telegramIncoming(telegramUpdate(['text' => $code->code()]));

    expect(LinkedAccount::query()->count())->toBe(0)
        ->and(telegramSent()[0]['text'])->toContain('invalid or has expired');
});

it('confirms a link that started from a command without replaying anything', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    Converse::bot('support', MessageHandler::class)->connection('telegram')->middleware(RequireLinkedAccount::class);

    telegramIncoming(telegramUpdate([
        'text' => '/status',
        'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 7]],
    ]));

    $token = Str::match('#/converse/accounts/link/([A-Za-z0-9]+)#', (string) json_encode(telegramSent()[0], JSON_UNESCAPED_SLASHES));

    $this->actingAs($this->account)->postJson("/converse/accounts/link/{$token}")->assertOk();

    expect(telegramSent())->toHaveCount(2)
        ->and(telegramSent()[1]['text'])->toContain('Your account is connected')
        ->and($this->handled)->toBeEmpty();
});
