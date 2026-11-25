<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\Accounts\RequireLinkedAccount;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Events\AccountLinked;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\FinishAccountLink;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\AppAccount;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function sentLinkToken(ClientRequest $request): string
{
    $body = (string) json_encode($request->data(), JSON_UNESCAPED_SLASHES);

    return Str::match('#/converse/accounts/link/([A-Za-z0-9]+)#', $body);
}

function slackEvent(string $fixture): Message
{
    [$message] = iterator_to_array(Converse::connection('slack')->events(payload("slack/{$fixture}")));

    return $message;
}

beforeEach(function (): void {
    AppAccount::createTable();

    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Http::fake([
        'slack.com/api/users.info' => Http::response(['ok' => true, 'user' => ['id' => 'U123', 'name' => 'jane', 'profile' => ['display_name' => 'Jane Doe']]]),
        'slack.com/*' => Http::response(['ok' => true, 'ts' => '1700000000.000500', 'channel' => 'D123']),
    ]);

    $this->handled = collect();
    MessageHandler::$callback = fn (Message $message) => $this->handled->push([$message->text(), $message->account()?->getKey()]);

    Converse::bot('support', MessageHandler::class)->connection('slack')->middleware(RequireLinkedAccount::class);

    Converse::linkAccountView(fn (PendingLink $link, Request $request): array => [
        'platform' => $link->platform(),
        'user' => $link->user()->id(),
        'username' => $link->user()->username(),
        'action' => $link->url(),
        'expires' => $link->expiresAt()->getTimestamp(),
    ]);

    $this->account = AppAccount::query()->create(['name' => 'Taylor']);
});

it('sends an unlinked user in a channel a private link instead of handling the message', function (): void {
    Converse::incoming('support', slackEvent('app_mention'));

    $ephemeral = slackRequests('chat.postEphemeral')->sole();

    expect($this->handled)->toBeEmpty()
        ->and($ephemeral['user'])->toBe('U123')
        ->and($ephemeral['channel'])->toBe('C123')
        ->and(slackRequests('chat.postMessage'))->toBeEmpty()
        ->and(sentLinkToken($ephemeral))->toHaveLength(40);
});

it('sends the link in the direct message it came from', function (): void {
    Converse::incoming('support', slackEvent('direct_message'));

    $sent = slackRequests('chat.postMessage')->sole();

    expect($sent['channel'])->toBe('D123')
        ->and(slackRequests('chat.postEphemeral'))->toBeEmpty()
        ->and(sentLinkToken($sent))->toHaveLength(40);
});

it('shows the registered confirmation view for a pending link', function (): void {
    $this->freezeTime();

    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->actingAs($this->account)
        ->get("/converse/accounts/link/{$token}")
        ->assertOk()
        ->assertExactJson([
            'platform' => 'slack',
            'user' => 'U123',
            'username' => 'jane',
            'action' => route('converse.accounts.link.store', ['token' => $token]),
            'expires' => now()->addSeconds(config('converse.accounts.ttl'))->getTimestamp(),
        ]);
});

it('requires a signed in user to view or confirm a link', function (): void {
    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->getJson("/converse/accounts/link/{$token}")->assertUnauthorized();
    $this->postJson("/converse/accounts/link/{$token}")->assertUnauthorized();

    expect(LinkedAccount::query()->count())->toBe(0);
});

it('links the account, confirms privately, and replays the held message', function (): void {
    Event::fake([AccountLinked::class]);

    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->actingAs($this->account)
        ->post("/converse/accounts/link/{$token}")
        ->assertRedirect('/')
        ->assertSessionHas('converse.linked', 'slack');

    $linked = LinkedAccount::query()->sole();

    expect($linked->connection)->toBe('slack')
        ->and($linked->external_id)->toBe('U123')
        ->and($linked->user()->id())->toBe('U123')
        ->and($linked->account->is($this->account))->toBeTrue()
        ->and(slackRequests('chat.postEphemeral')->last()->data())->toMatchArray(['user' => 'U123', 'text' => 'Your account is connected.'])
        ->and($this->handled->all())->toBe([[slackEvent('app_mention')->text(), $this->account->getKey()]])
        ->and(Converse::linkedAccount('slack', 'U123')?->is($this->account))->toBeTrue();

    Event::assertDispatched(AccountLinked::class, fn (AccountLinked $event): bool => $event->account()->is($this->account) && $event->linkedAccount()->is($linked));
});

it('accepts each link only once', function (): void {
    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->actingAs($this->account)->postJson("/converse/accounts/link/{$token}")->assertOk()->assertExactJson(['connection' => 'slack']);
    $this->actingAs($this->account)->postJson("/converse/accounts/link/{$token}")->assertNotFound();
    $this->actingAs($this->account)->get("/converse/accounts/link/{$token}")->assertNotFound();
});

it('rejects unknown and expired links', function (): void {
    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->actingAs($this->account)->get('/converse/accounts/link/'.Str::random(40))->assertNotFound();

    $this->travel(config('converse.accounts.ttl') + 1)->seconds();

    $this->actingAs($this->account)->post("/converse/accounts/link/{$token}")->assertNotFound();

    expect(LinkedAccount::query()->count())->toBe(0);
});

it('drops other bots without sending them a link', function (): void {
    Converse::incoming('support', Message::make(new Thread('slack', 'C123'), 'beep', new User('B999', isBot: true), new DateTimeImmutable)->withMention());

    expect($this->handled)->toBeEmpty()
        ->and(slackRequests('chat.postEphemeral'))->toBeEmpty()
        ->and(slackRequests('chat.postMessage'))->toBeEmpty();
});

it('never links anonymous users or bots', function (): void {
    expect(Converse::linkedAccount('slack', new User('B999', isBot: true)))->toBeNull()
        ->and(Converse::linkedAccount('slack', User::anonymous()))->toBeNull()
        ->and(fn () => Converse::linkAccount('slack', new User('B999', isBot: true), $this->account))
        ->toThrow(ConverseException::class, 'cannot be linked');
});

it('lets a linked user straight through', function (): void {
    Converse::linkAccount('slack', 'U123', $this->account);

    Converse::incoming('support', slackEvent('app_mention'));

    expect($this->handled->all())->toBe([[slackEvent('app_mention')->text(), $this->account->getKey()]])
        ->and(slackRequests('chat.postEphemeral'))->toBeEmpty();
});

it('unlinks a platform account', function (): void {
    Converse::linkAccount('slack', 'U123', $this->account);

    expect(Converse::unlinkAccount('slack', 'U123'))->toBeTrue()
        ->and(Converse::unlinkAccount('slack', 'U123'))->toBeFalse()
        ->and(Converse::linkedAccount('slack', 'U123'))->toBeNull();
});

it('offers the same link until the user links', function (): void {
    Converse::incoming('support', slackEvent('direct_message'));
    Converse::incoming('support', slackEvent('direct_message')->withId('1700000000.000900'));

    $sent = slackRequests('chat.postMessage');

    expect($sent)->toHaveCount(2)
        ->and(sentLinkToken($sent->last()))->toBe(sentLinkToken($sent->first()));
});

it('links an account from a code sent in a direct message', function (): void {
    $code = Converse::linkCode($this->account, 'slack');

    expect($code->url())->toBeNull();

    Converse::incoming('support', slackEvent('direct_message')->withText($code->code()));

    expect(Converse::linkedAccount('slack', 'U123')?->is($this->account))->toBeTrue()
        ->and(slackRequests('chat.postMessage')->sole()['text'])->toBe('Your account is connected.')
        ->and($this->handled)->toBeEmpty();
});

it('never moves a linked platform account with a code', function (): void {
    $previous = AppAccount::query()->create(['name' => 'Previous']);

    Converse::linkAccount('slack', 'U123', $previous);
    Converse::incoming('support', slackEvent('direct_message')->withText(Converse::linkCode($this->account, 'slack')->code()));

    expect(Converse::linkedAccount('slack', 'U123')?->is($previous))->toBeTrue()
        ->and(slackRequests('chat.postMessage')->sole()['text'])->toContain('already connected to a different account');
});

it('explains how to register the confirmation view when none is registered', function (): void {
    $this->app->forgetInstance(AccountLinker::class);
    $this->withoutExceptionHandling();

    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    expect(fn () => $this->actingAs($this->account)->get("/converse/accounts/link/{$token}"))
        ->toThrow(ConverseException::class, 'Converse::linkAccountView()');
});

it('confirms the link once when the replay is retried', function (): void {
    Queue::fake([FinishAccountLink::class]);

    Converse::incoming('support', slackEvent('app_mention'));

    $token = sentLinkToken(slackRequests('chat.postEphemeral')->sole());

    $this->actingAs($this->account)->post("/converse/accounts/link/{$token}");

    $job = Queue::pushed(FinishAccountLink::class)->sole();
    $handle = MessageHandler::$callback;

    MessageHandler::$callback = fn (): never => throw new RuntimeException('Replay failed.');

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Replay failed.');

    MessageHandler::$callback = $handle;

    app()->call([$job, 'handle']);

    $confirmations = slackRequests('chat.postEphemeral')->filter(fn (ClientRequest $request): bool => $request['text'] === 'Your account is connected.');

    expect($confirmations)->toHaveCount(1)
        ->and($this->handled)->toHaveCount(1);
});

it('leaves a held message alone when it can no longer be replayed', function (Closure $prepare, int $pending): void {
    Queue::fake([FinishAccountLink::class]);

    Converse::incoming('support', slackEvent('app_mention'));

    $this->actingAs($this->account)->post('/converse/accounts/link/'.sentLinkToken(slackRequests('chat.postEphemeral')->sole()));

    $job = Queue::pushed(FinishAccountLink::class)->sole();

    $prepare($job);

    app()->call([$job, 'handle']);

    expect($this->handled)->toBeEmpty()
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe($pending);
})->with([
    'the message was pruned' => [fn () => MessageModel::query()->forceDelete(), 0],
    'a turn is already scheduled' => [fn (FinishAccountLink $job) => app(ThreadCoordinator::class)->markScheduled($job->link()->thread(), 60), 1],
]);

it('does not redeem a code from a bot or an edited message', function (): void {
    $code = Converse::linkCode($this->account, 'slack')->code();
    $message = slackEvent('direct_message')->withText($code);

    Converse::incoming('support', Message::make($message->thread(), $code, new User('B999', isBot: true), new DateTimeImmutable)->withDirectMessage());
    Converse::incoming('support', new MessageUpdated($message));

    expect(LinkedAccount::query()->count())->toBe(0);

    Converse::incoming('support', $message);

    expect(Converse::linkedAccount('slack', 'U123')?->is($this->account))->toBeTrue();
});
