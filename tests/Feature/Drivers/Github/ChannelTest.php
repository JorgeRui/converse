<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Github\GithubDriver;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.github.token', 'test-token');
    config()->set('converse.connections.github.bot_username', 'converse-bot');

    $this->driver = Converse::connection('github');
});

it('resolves repository metadata for a thread channel', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['name' => 'converse', 'full_name' => 'laravel/converse'])]);

    $channel = new Thread('github', 'laravel/converse', '42')->channel();

    expect($channel->name())->toBe('converse')
        ->and($channel->isDirectMessage())->toBeFalse()
        ->and($channel->memberCount())->toBeNull()
        ->and($channel->id())->toBe('laravel/converse');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse');
});

it('falls back to the requested repository when GitHub answers without one', function (): void {
    Http::fake(['api.github.com/*' => Http::response([])]);

    $channel = $this->driver->getChannel('laravel/converse');

    expect($channel->id())->toBe('laravel/converse')
        ->and($channel->name())->toBeNull();
});

it('finds a repository by its full name', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['full_name' => 'laravel/converse'])]);

    expect($this->driver->findChannel('#laravel/converse')?->id())->toBe('laravel/converse');
});

it('finds a repository without looking it up again', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['name' => 'converse', 'full_name' => 'laravel/converse'])]);

    $channel = $this->driver->findChannel('laravel/converse');

    expect($channel?->name())->toBe('converse')
        ->and($channel?->memberCount())->toBeNull();

    Http::assertSentCount(1);
});

it('returns nothing for a repository GitHub cannot find', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    expect($this->driver->findChannel('laravel/nope'))->toBeNull();
});

it('surfaces repository lookup failures that are not a missing repository', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401)]);

    expect(fn () => $this->driver->findChannel('laravel/converse'))->toThrow(DriverRequestException::class, 'Bad credentials');
});

it('looks a GitHub user up by login', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['login' => 'janedoe', 'name' => 'Jane Doe', 'type' => 'User'])]);

    $user = $this->driver->findUser('@janedoe');

    expect($user?->id())->toBe('janedoe')
        ->and($user?->name())->toBe('Jane Doe')
        ->and($this->driver->getUser('janedoe')?->username())->toBe('janedoe');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/users/janedoe');
});

it('returns nothing for a login GitHub cannot find', function (): void {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    expect($this->driver->getUser('nobody'))->toBeNull();
});

it('mentions GitHub users by login', function (): void {
    expect($this->driver->mention('@janedoe')->content())->toBe('@janedoe')
        ->and($this->driver->mention(new User('janedoe', username: 'janedoe'))->content())->toBe('@janedoe')
        ->and($this->driver->mention(new User('janedoe'))->content())->toBe('@janedoe');
});

it('reads an issue thread newest first with its body last', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/converse/issues/42' => Http::response([
            'body' => 'Deploys hang.',
            'user' => ['login' => 'janedoe'],
            'created_at' => '2026-01-01T10:00:00Z',
            'updated_at' => '2026-01-01T10:00:00Z',
        ]),
        'api.github.com/repos/laravel/converse/issues/42/comments*' => Http::response([
            ['id' => 5001, 'body' => 'Any update?', 'user' => ['login' => 'janedoe'], 'created_at' => '2026-01-02T09:00:00Z', 'updated_at' => '2026-01-02T09:00:00Z'],
            ['id' => 5002, 'body' => 'Looking now.', 'user' => ['login' => 'converse-bot'], 'created_at' => '2026-01-02T09:05:00Z', 'updated_at' => '2026-01-02T09:06:00Z'],
        ]),
    ]);

    $messages = collect($this->driver->listMessages(new Thread('github', 'laravel/converse', '42')));

    expect($messages->map->id()->all())->toBe(['comment:5002', 'comment:5001', 'issue:42'])
        ->and($messages->first())->toBeInstanceOf(Message::class)
        ->and($messages->first()->isEdited())->toBeTrue()
        ->and($messages->first()->user()->isSelf())->toBeTrue();
});

it('reads the newest page first and stops once the limit is met', function (): void {
    $comments = fn (int $from, int $to): array => collect(range($from, $to))
        ->map(fn (int $id): array => ['id' => $id, 'body' => "Comment {$id}", 'user' => ['login' => 'janedoe']])
        ->all();

    Http::fake(fn ($request) => match (true) {
        str_contains($request->url(), '&page=3') => Http::response($comments(201, 201)),
        str_contains($request->url(), '&page=2') => Http::response($comments(101, 200)),
        default => Http::response($comments(1, 100), 200, [
            'Link' => '<https://api.github.com/repositories/1/issues/42/comments?per_page=100&page=2>; rel="next", <https://api.github.com/repositories/1/issues/42/comments?per_page=100&page=3>; rel="last"',
        ]),
    });

    $messages = collect($this->driver->listMessages(new Thread('github', 'laravel/converse', '42'), 2));

    expect($messages->map->id()->all())->toBe(['comment:201', 'comment:200']);

    Http::assertSentCount(3);
});

it('reads only the comments belonging to a review thread', function (): void {
    Http::fake(['api.github.com/repos/laravel/converse/pulls/17/comments*' => Http::response([
        ['id' => 7001, 'body' => 'Why page twice?', 'user' => ['login' => 'janedoe']],
        ['id' => 7002, 'in_reply_to_id' => 7001, 'body' => 'Rate limits.', 'user' => ['login' => 'converse-bot']],
        ['id' => 7500, 'body' => 'Unrelated line note.', 'user' => ['login' => 'janedoe']],
    ])]);

    $messages = collect($this->driver->listMessages(new Thread('github', 'laravel/converse', '17:review:7001'), 10));

    expect($messages->map->id()->all())->toBe(['review_comment:7002', 'review_comment:7001']);
});

it('pages backwards from the message identifier it is given as a cursor', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/converse/issues/42' => Http::response(['body' => 'Deploys hang.', 'user' => ['login' => 'janedoe']]),
        'api.github.com/repos/laravel/converse/issues/42/comments*' => Http::response([
            ['id' => 5001, 'body' => 'Any update?', 'user' => ['login' => 'janedoe']],
            ['id' => 5002, 'body' => 'Looking now.', 'user' => ['login' => 'converse-bot']],
        ]),
    ]);

    $thread = new Thread('github', 'laravel/converse', '42');

    expect(collect($this->driver->listMessages($thread, 10, 'comment:5002'))->map->id()->all())->toBe(['comment:5001', 'issue:42'])
        ->and(collect($this->driver->listMessages($thread, 10, 'comment:5001'))->map->id()->all())->toBe(['issue:42'])
        ->and(collect($this->driver->listMessages($thread, 10, 'issue:42'))->all())->toBeEmpty()
        ->and(collect($this->driver->listMessages($thread, 10, 'comment:9999'))->all())->toBeEmpty();
});

it('reads nothing at the repository level', function (): void {
    Http::fake();

    expect(collect($this->driver->listMessages(new Thread('github', 'laravel/converse')))->all())->toBeEmpty();

    Http::assertNothingSent();
});

it('talks to a GitHub Enterprise API when one is configured', function (): void {
    Http::fake(['github.example.com/*' => Http::response(['id' => 5001])]);

    new GithubDriver(['name' => 'github', 'driver' => 'github', 'base_url' => 'https://github.example.com/api/v3/'])
        ->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://github.example.com/api/v3/repos/laravel/converse/issues/42/comments');
});
