<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.github.token', 'test-token');
    config()->set('converse.connections.github.bot_username', 'converse-bot');

    $this->driver = Converse::connection('github');
});

it('comments on the issue behind a thread', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['id' => 5002])]);

    $sent = $this->driver->createMessage(new Thread('github', 'laravel/converse', '42'), Markdown::make('**Shipped.**'));

    expect($sent->id())->toBe('comment:5002');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/42/comments'
        && $request['body'] === '**Shipped.**'
        && $request->hasHeader('Authorization', 'Bearer test-token')
        && $request->hasHeader('X-GitHub-Api-Version', '2022-11-28'));
});

it('replies inside a pull request review thread', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['id' => 7003])]);

    $sent = $this->driver->createMessage(new Thread('github', 'laravel/converse', '17:rc:7001'), 'On it.');

    expect($sent->id())->toBe('review_comment:7003');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse/pulls/17/comments/7001/replies'
        && $request['body'] === 'On it.');
});

it('renders a card as GitHub flavored markdown', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['id' => 5003])]);

    $card = Card::make('Deploy finished')->withSubtitle('production')->add(Text::make('Took 42 seconds.'));

    $this->driver->createMessage(new Thread('github', 'laravel/converse', '42'), $card);

    Http::assertSent(fn ($request): bool => $request['body'] === "**Deploy finished**\n\n_production_\n\nTook 42 seconds.");
});

it('refuses to comment without an issue or pull request', function (): void {
    Http::fake();

    expect(fn () => $this->driver->createMessage(new Thread('github', 'laravel/converse'), 'Hello'))
        ->toThrow(DriverException::class, 'GitHub messages require an issue or pull request thread.');

    Http::assertNothingSent();
});

it('edits every kind of GitHub comment', function (string $messageId, string $url): void {
    Http::fake(['api.github.com/*' => Http::response(['id' => 1])]);

    $sent = $this->driver->updateMessage(new Thread('github', 'laravel/converse', '42'), $messageId, 'Updated.');

    expect($sent->id())->toBe($messageId);

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request->url() === $url
        && $request['body'] === 'Updated.');
})->with([
    ['comment:5001', 'https://api.github.com/repos/laravel/converse/issues/comments/5001'],
    ['review_comment:7002', 'https://api.github.com/repos/laravel/converse/pulls/comments/7002'],
    ['issue:42', 'https://api.github.com/repos/laravel/converse/issues/42'],
]);

it('refuses to work with a message identifier it did not issue', function (): void {
    Http::fake();

    expect(fn () => $this->driver->updateMessage(new Thread('github', 'laravel/converse', '42'), '5001', 'Updated.'))
        ->toThrow(DriverException::class, 'Unable to resolve the GitHub comment [5001].');
});

it('deletes a comment', function (): void {
    Http::fake(['api.github.com/*' => Http::response([], 204)]);

    $this->driver->deleteMessage(new Thread('github', 'laravel/converse', '42'), 'comment:5001');

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/comments/5001');
});

it('refuses to delete an issue body', function (): void {
    Http::fake();

    expect(fn () => $this->driver->deleteMessage(new Thread('github', 'laravel/converse', '42'), 'issue:42'))
        ->toThrow(DriverException::class, 'GitHub cannot delete the body of an issue or pull request.');

    Http::assertNothingSent();
});

it('maps reactions onto the GitHub reaction contents', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['id' => 1])]);

    $thread = new Thread('github', 'laravel/converse', '42');

    $this->driver->createReaction($thread, 'comment:5001', Emoji::Thinking);
    $this->driver->createReaction($thread, 'issue:42', 'hooray');
    $this->driver->createReaction($thread, 'review_comment:7002', '+1');

    expect(Http::recorded()->map(fn (array $exchange): string => $exchange[0]->url().'|'.$exchange[0]['content'])->all())->toBe([
        'https://api.github.com/repos/laravel/converse/issues/comments/5001/reactions|confused',
        'https://api.github.com/repos/laravel/converse/issues/42/reactions|hooray',
        'https://api.github.com/repos/laravel/converse/pulls/comments/7002/reactions|+1',
    ]);
});

it('refuses reactions GitHub does not offer', function (): void {
    Http::fake();

    expect(fn () => $this->driver->createReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Fire))
        ->toThrow(DriverException::class, 'GitHub only supports the reactions [+1, -1, laugh, confused, heart, hooray, rocket, eyes].');

    Http::assertNothingSent();
});

it('removes only the reaction the bot left itself', function (): void {
    Http::fake(['api.github.com/*' => Http::response([
        ['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'janedoe']],
        ['id' => 12, 'content' => 'rocket', 'user' => ['login' => 'converse-bot']],
        ['id' => 13, 'content' => 'eyes', 'user' => ['login' => 'converse-bot']],
    ])]);

    $this->driver->deleteReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Eyes);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/laravel/converse/issues/comments/5001/reactions/13');
});

it('leaves reactions alone when the bot has not reacted', function (): void {
    Http::fake(['api.github.com/*' => Http::response([['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'janedoe']]])]);

    $this->driver->deleteReaction(new Thread('github', 'laravel/converse', '42'), 'comment:5001', Emoji::Eyes);

    Http::assertSentCount(1);
});

it('reports rejected GitHub API calls without leaking the token', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    expect(fn () => $this->driver->createMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(DriverRequestException::class, 'GitHub API call [POST repos/laravel/converse/issues/42/comments] failed with status [404] and error [Not Found].');
});

it('scrubs the token out of connection failures', function (): void {
    Http::fake(fn (): never => throw new ConnectionException('cURL error 7: could not connect to https://api.github.com?token=test-token'));

    expect(fn () => $this->driver->createMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(ConnectionException::class, 'cURL error 7: could not connect to https://api.github.com?token=[redacted]');
});

it('leaves connection failures without the token untouched', function (): void {
    Http::fake(fn (): never => throw new ConnectionException(new ConnectException('cURL error 28: timeout', new Request('POST', 'https://api.github.com'))->getMessage()));

    expect(fn () => $this->driver->createMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(ConnectionException::class, 'cURL error 28: timeout');
});
