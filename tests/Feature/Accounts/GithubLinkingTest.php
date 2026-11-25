<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\Accounts\RequireLinkedAccount;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Tests\Fixtures\AppAccount;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\User;

/**
 * @param  array<string, mixed>  $responses
 */
function fakeGithubAccounts(int $janeId = 101, array $responses = []): void
{
    githubFake([
        '*/users/janedoe' => Http::response(['id' => $janeId, 'login' => 'janedoe']),
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_test']),
        'api.github.com/user' => Http::response(['id' => 101, 'login' => 'janedoe', 'name' => 'Jane Doe']),
        '*/issues/42/comments' => Http::response(['id' => 9001, 'body' => 'ok']),
        ...$responses,
    ]);
}

function githubLinkComment(string $body = '@converse can you help?', string $id = '5001', ?int $userId = null): void
{
    $payload = payload('github/issue_comment');
    $payload['comment']['body'] = $body;
    $payload['comment']['id'] = $id;

    if ($userId !== null) {
        $payload['comment']['user']['id'] = $userId;
    }

    foreach (Converse::connection('github')->events($payload) as $event) {
        Converse::incoming('support', $event);
    }
}

/**
 * @return array<int, string>
 */
function githubCommentBodies(): array
{
    return collect(Http::recorded())
        ->map(fn (array $exchange): ClientRequest => $exchange[0])
        ->filter(fn (ClientRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/42/comments'))
        ->map(fn (ClientRequest $request): string => (string) $request['body'])
        ->values()
        ->all();
}

function authorizationState(TestResponse $response): string
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

function authorizeLinkFrom(string $body): string
{
    return Str::match('#/converse/accounts/github/authorize\?link=([A-Za-z0-9]+)#', $body);
}

beforeEach(function (): void {
    AppAccount::createTable();

    config()->set('converse.connections.github', [
        'driver' => 'github',
        'app_id' => '12345',
        'private_key' => githubPrivateKey(),
        'webhook_secret' => 'secret',
        'client_id' => 'Iv1.client',
        'client_secret' => 'client-secret',
    ]);

    $this->handled = collect();
    MessageHandler::$callback = fn (Message $message) => $this->handled->push([$message->text(), $message->account()?->getKey()]);

    Converse::bot('support', MessageHandler::class)->connection('github')->middleware(RequireLinkedAccount::class);

    $this->account = AppAccount::query()->create(['name' => 'Taylor']);
});

it('posts an oauth link rather than a confirmation link in public threads', function (): void {
    fakeGithubAccounts();

    githubLinkComment();

    $bodies = githubCommentBodies();

    expect($this->handled)->toBeEmpty()
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->not->toContain('/converse/accounts/link/')
        ->and(authorizeLinkFrom($bodies[0]))->toHaveLength(40);
});

it('prompts each unlinked user once per public thread', function (): void {
    fakeGithubAccounts();

    githubLinkComment();
    githubLinkComment('@converse still there?', '5002');

    expect(githubCommentBodies())->toHaveCount(1);

    $this->travel(config('converse.accounts.ttl') + 1)->seconds();

    githubLinkComment('@converse hello?', '5003');

    expect(githubCommentBodies())->toHaveCount(2);
});

it('redirects to github with a state bound to the session', function (): void {
    fakeGithubAccounts();

    $response = $this->actingAs($this->account)->get('/converse/accounts/github/authorize?link=abc');

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://github.com/login/oauth/authorize?')
        ->and($query)->toMatchArray([
            'client_id' => 'Iv1.client',
            'redirect_uri' => route('converse.accounts.callback', ['connection' => 'github']),
        ])
        ->and($query['state'])->toHaveLength(40);
});

it('links the oauth user by their numeric id and finishes the pending link', function (): void {
    fakeGithubAccounts();

    githubLinkComment();

    $token = authorizeLinkFrom(githubCommentBodies()[0]);

    $state = authorizationState($this->actingAs($this->account)->get("/converse/accounts/github/authorize?link={$token}"));

    $this->get("/converse/accounts/github/callback?code=oauth-code&state={$state}")
        ->assertRedirect('/');

    expect(LinkedAccount::query()->sole()->only(['connection', 'external_id']))->toBe(['connection' => 'github', 'external_id' => '101'])
        ->and(githubCommentBodies()[1])->toContain('Your account is connected.')
        ->and($this->handled->all())->toBe([['@converse can you help?', $this->account->getKey()]]);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://github.com/login/oauth/access_token'
        && $request['code'] === 'oauth-code'
        && $request['client_secret'] === 'client-secret');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.github.com/user'
        && $request->hasHeader('Authorization', 'Bearer gho_test'));
});

it('does not finish a pending link for a different github user', function (): void {
    fakeGithubAccounts(responses: ['api.github.com/user' => Http::response(['id' => 303, 'login' => 'octocat'])]);

    githubLinkComment();

    $token = authorizeLinkFrom(githubCommentBodies()[0]);

    $state = authorizationState($this->actingAs($this->account)->get("/converse/accounts/github/authorize?link={$token}"));
    $this->get("/converse/accounts/github/callback?code=oauth-code&state={$state}")->assertRedirect('/');

    expect(LinkedAccount::query()->sole()->external_id)->toBe('303')
        ->and($this->handled)->toBeEmpty()
        ->and(githubCommentBodies())->toHaveCount(1);
});

it('refuses to confirm a public github link without oauth', function (): void {
    fakeGithubAccounts();

    githubLinkComment();

    $token = authorizeLinkFrom(githubCommentBodies()[0]);
    $intruder = AppAccount::query()->create(['name' => 'Intruder']);

    $this->actingAs($intruder)->get("/converse/accounts/link/{$token}")->assertNotFound();
    $this->actingAs($intruder)->post("/converse/accounts/link/{$token}")->assertNotFound();

    expect(LinkedAccount::query()->count())->toBe(0)
        ->and($this->handled)->toBeEmpty();

    $state = authorizationState($this->actingAs($this->account)->get("/converse/accounts/github/authorize?link={$token}"));
    $this->get("/converse/accounts/github/callback?code=oauth-code&state={$state}");

    expect(LinkedAccount::query()->sole()->account->is($this->account))->toBeTrue()
        ->and($this->handled->all())->toBe([['@converse can you help?', $this->account->getKey()]]);
});

it('rejects a callback whose state does not match the session', function (): void {
    fakeGithubAccounts();

    $this->actingAs($this->account)->get('/converse/accounts/github/authorize');

    $this->get('/converse/accounts/github/callback?code=oauth-code&state=forged')->assertForbidden();

    expect(LinkedAccount::query()->count())->toBe(0);
});

it('rejects a callback that carries no oauth code', function (): void {
    fakeGithubAccounts();

    $state = authorizationState($this->actingAs($this->account)->get('/converse/accounts/github/authorize'));

    $this->get("/converse/accounts/github/callback?error=access_denied&state={$state}")->assertForbidden();

    expect(LinkedAccount::query()->count())->toBe(0);
});

it('stops honoring a link once the login belongs to someone else', function (): void {
    fakeGithubAccounts(janeId: 202);

    LinkedAccount::query()->create([
        'connection' => 'github',
        'external_id' => '101',
        'account_type' => $this->account->getMorphClass(),
        'account_id' => $this->account->getKey(),
    ]);

    githubLinkComment();

    expect($this->handled)->toBeEmpty()
        ->and(Converse::linkedAccount('github', 'janedoe'))->toBeNull();
});

it('trusts the author id in the webhook over a cached lookup', function (): void {
    fakeGithubAccounts();

    Converse::linkAccount('github', 'janedoe', $this->account);

    githubLinkComment(userId: 202);

    expect($this->handled)->toBeEmpty()
        ->and(githubCommentBodies())->toHaveCount(1);

    githubLinkComment('@converse it is me again', '5002', userId: 101);

    expect($this->handled->all())->toBe([['@converse it is me again', $this->account->getKey()]]);
});

it('links the signed in user from an app created code', function (): void {
    fakeGithubAccounts();

    $state = authorizationState($this->actingAs($this->account)->get((string) Converse::linkCode($this->account, 'github')->url()));

    $this->get("/converse/accounts/github/callback?code=oauth-code&state={$state}")->assertRedirect('/');

    expect(Converse::linkedAccount('github', 'janedoe')?->is($this->account))->toBeTrue();
});

it('does not offer oauth for connections that cannot authorize accounts', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');

    $this->actingAs($this->account)->get('/converse/accounts/slack/authorize')->assertNotFound();
    $this->actingAs($this->account)->get('/converse/accounts/missing/authorize')->assertNotFound();
});

it('has no account key for a user without a login', function (): void {
    expect(Converse::connection('github')->accountKey(new User('')))->toBeNull();
});

it('reports github oauth failures', function (int $status, array $token, string $error): void {
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response($token, $status),
        'api.github.com/user' => Http::response(['message' => 'Bad credentials']),
    ]);

    expect(fn () => Converse::connection('github')->authorizedUser('oauth-code', 'https://example.com/callback'))
        ->toThrow(DriverException::class, $error);
})->with([
    'rejected exchange' => [500, ['error' => 'bad'], 'rejected the OAuth code exchange'],
    'missing token' => [200, ['error' => 'bad_verification_code'], 'did not return an OAuth access token'],
    'missing user' => [200, ['access_token' => 'gho_test'], 'did not return the authorized user'],
]);

it('requires oauth credentials to authorize accounts', function (): void {
    config()->set('converse.connections.github.client_id');

    expect(fn () => Converse::connection('github')->authorizationUrl('https://example.com/callback', 'state'))
        ->toThrow(DriverException::class, 'has no [client_id] configured');
});
