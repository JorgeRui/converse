<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

function githubInstallations(): void
{
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/site/installation' => Http::response(['id' => 111]),
        '*/repos/jane/site/installation' => Http::response(['id' => 222]),
        '*/app/installations/111/access_tokens' => Http::response(['token' => 'ghs_acme']),
        '*/app/installations/222/access_tokens' => Http::response(['token' => 'ghs_jane']),
        '*/repos/*' => Http::response(['id' => 9001]),
    ]);
}

function githubDelivery(string $repository, int $installation, array $overrides = []): array
{
    return [
        ...payload('github/issue_comment'),
        'repository' => ['full_name' => $repository],
        'installation' => ['id' => $installation],
        ...$overrides,
    ];
}

function githubMints(): int
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens'))->count();
}

beforeEach(function (): void {
    config()->set('converse.connections.github.app_id', '12345');
    config()->set('converse.connections.github.private_key', githubPrivateKey());

    $this->driver = Converse::connection('github');
});

it('keeps every account on its own installation when repositories share a name', function (): void {
    githubInstallations();

    $this->driver->sendMessage(new Thread('github', 'acme/site', '1'), 'Hello');
    $this->driver->sendMessage(new Thread('github', 'jane/site', '1'), 'Hello');
    $this->driver->sendMessage(new Thread('github', 'acme/site', '2'), 'Hello again');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/site/issues/1/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_acme'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/jane/site/issues/1/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_jane'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/site/issues/2/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_acme'));

    expect(githubMints())->toBe(2);
});

it('takes each repository installation from the delivery that names it', function (): void {
    githubInstallations();

    iterator_to_array($this->driver->events(githubDelivery('acme/site', 111)));
    iterator_to_array($this->driver->events(githubDelivery('jane/site', 222)));

    $this->driver->sendMessage(new Thread('github', 'jane/site', '42'), 'Hello');
    $this->driver->sendMessage(new Thread('github', 'acme/site', '42'), 'Hello');

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/installation'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/repos/jane/site/') && $request->hasHeader('Authorization', 'Bearer ghs_jane'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/repos/acme/site/') && $request->hasHeader('Authorization', 'Bearer ghs_acme'));
});

it('normalizes a comment the same for personal and organization repositories, public or private', function (string $owner, string $type, bool $private): void {
    githubInstallations();

    $repository = ['full_name' => "{$owner}/site", 'private' => $private, 'owner' => ['login' => $owner, 'type' => $type]];

    [$event] = iterator_to_array($this->driver->events(githubDelivery("{$owner}/site", 1, ['repository' => $repository])));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->thread()->channel()->id())->toBe("{$owner}/site")
        ->and($event->thread()->id())->toBe('42')
        ->and($event->eventId())->toBe("created:{$owner}/site:comment:5001")
        ->and($event->user()->isSelf())->toBeFalse();
})->with([
    'personal public' => ['jane', 'User', false],
    'personal private' => ['jane', 'User', true],
    'organization public' => ['acme', 'Organization', false],
    'organization private' => ['acme', 'Organization', true],
]);

it('treats the app as itself in every account it is installed on', function (): void {
    githubInstallations();

    $comment = [...payload('github/issue_comment')['comment'], 'user' => ['login' => 'converse[bot]', 'type' => 'Bot']];

    [$acme] = iterator_to_array($this->driver->events(githubDelivery('acme/site', 111, ['comment' => $comment])));
    [$jane] = iterator_to_array($this->driver->events(githubDelivery('jane/site', 222, ['comment' => $comment])));

    expect($acme->user()->isSelf())->toBeTrue()
        ->and($jane->user()->isSelf())->toBeTrue();
});

it('answers a fork pull request on the repository it targets', function (): void {
    githubInstallations();

    $payload = githubDelivery('acme/site', 111, ['action' => 'opened']);
    unset($payload['issue'], $payload['comment']);
    $payload['pull_request'] = [
        'number' => 17,
        'body' => 'Fixes a typo. @converse please review.',
        'user' => ['login' => 'contributor', 'type' => 'User'],
        'created_at' => '2026-01-02T09:00:00Z',
        'updated_at' => '2026-01-02T09:00:00Z',
        'base' => ['repo' => ['full_name' => 'acme/site']],
        'head' => ['repo' => ['full_name' => 'contributor/site', 'fork' => true]],
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    $this->driver->sendMessage($event->thread(), 'Looks good.');

    expect($event->thread()->channel()->id())->toBe('acme/site')
        ->and($event->user()->id())->toBe('contributor')
        ->and($event->isMention())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/site/issues/17/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_acme'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'contributor'));
});

it('replies to a fork pull request review comment through the target repository', function (): void {
    githubInstallations();

    $payload = [...payload('github/review_comment'), 'repository' => ['full_name' => 'acme/site'], 'installation' => ['id' => 111]];

    [$event] = iterator_to_array($this->driver->events($payload));

    $this->driver->sendMessage($event->thread(), 'Fixed.');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/site/pulls/17/comments/7001/replies'
        && $request->hasHeader('Authorization', 'Bearer ghs_acme'));
});

it('starts serving a repository as soon as the installation gains access to it', function (): void {
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/site/installation' => Http::sequence()
            ->push(['message' => 'Not Found'], 404)
            ->push(['id' => 111]),
        '*/app/installations/111/access_tokens' => Http::response(['token' => 'ghs_acme']),
        '*/repos/acme/site/issues/1/comments' => Http::response(['id' => 9001]),
    ]);

    $thread = new Thread('github', 'acme/site', '1');

    expect(fn (): SentMessage => $this->driver->sendMessage($thread, 'Hello'))->toThrow(DriverRequestException::class, 'Not Found')
        ->and($this->driver->sendMessage($thread, 'Hello')->id())->toBe('comment:9001');
});

it('treats a repository outside the installation as not found', function (): void {
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/secret/installation' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect($this->driver->findChannel('acme/secret'))->toBeNull();
});

it('looks users up through the installation that last delivered a webhook', function (): void {
    githubInstallations();
    Http::fake(['*/users/*' => Http::response(['login' => 'janedoe'])]);

    iterator_to_array($this->driver->events(githubDelivery('jane/site', 222)));

    $this->driver->getUser('janedoe');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/users/janedoe'
        && $request->hasHeader('Authorization', 'Bearer ghs_jane'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'app/installations?per_page'));
});

it('finds the new installation after the app is reinstalled and its token is revoked', function (): void {
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/site/installation' => Http::sequence()->push(['id' => 111])->push(['id' => 333]),
        '*/app/installations/111/access_tokens' => Http::response(['token' => 'ghs_old']),
        '*/app/installations/333/access_tokens' => Http::response(['token' => 'ghs_new']),
        '*/repos/acme/site/issues/1/comments' => Http::sequence()
            ->push(['id' => 1])
            ->push(['message' => 'Bad credentials'], 401)
            ->push(['id' => 2]),
    ]);

    $thread = new Thread('github', 'acme/site', '1');

    $this->driver->sendMessage($thread, 'First');

    expect($this->driver->sendMessage($thread, 'Second')->id())->toBe('comment:2');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/comments') && $request->hasHeader('Authorization', 'Bearer ghs_new'));
});

it('finds the new installation when the cached one no longer issues tokens', function (): void {
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/site/installation' => Http::sequence()->push(['id' => 111])->push(['id' => 333]),
        '*/app/installations/111/access_tokens' => Http::response(['message' => 'Not Found'], 404),
        '*/app/installations/333/access_tokens' => Http::response(['token' => 'ghs_new']),
        '*/repos/acme/site/issues/1/comments' => Http::response(['id' => 1]),
    ]);

    expect($this->driver->sendMessage(new Thread('github', 'acme/site', '1'), 'Hello')->id())->toBe('comment:1');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/comments') && $request->hasHeader('Authorization', 'Bearer ghs_new'));
});

it('gives up after one retry when the installation still refuses to issue tokens', function (): void {
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/repos/acme/site/installation' => Http::response(['id' => 111]),
        '*/app/installations/111/access_tokens' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(fn (): SentMessage => $this->driver->sendMessage(new Thread('github', 'acme/site', '1'), 'Hello'))
        ->toThrow(DriverRequestException::class, 'Not Found')
        ->and(githubMints())->toBe(2);
});
