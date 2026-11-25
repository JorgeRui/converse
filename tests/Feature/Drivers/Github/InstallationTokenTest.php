<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Laravel\Converse\Thread;

function githubTokenMints(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens'))
        ->map(fn (array $exchange): array => $exchange[0]->data())
        ->values()
        ->all();
}

it('returns the installation token of a repository unscoped and reuses it', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_installation']),
    ]);

    $driver = githubApp();

    expect($driver->installationToken('laravel/converse', scoped: false))->toBe('ghs_installation')
        ->and($driver->installationToken('laravel/converse', scoped: false))->toBe('ghs_installation')
        ->and(Http::recorded())->toHaveCount(2)
        ->and(githubTokenMints())->toBe([[]]);
});

it('shares the installation token with the calls the driver makes', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_installation']),
        'api.github.com/repos/*' => Http::response(['id' => 5002]),
    ]);

    $driver = githubApp();

    $driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello');

    expect($driver->installationToken('laravel/converse', scoped: false))->toBe('ghs_installation')
        ->and(githubTokenMints())->toHaveCount(1);
});

it('scopes a token to the repository by default and caches it apart from the installation token', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/*/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations/678/access_tokens' => Http::sequence()
            ->push(['token' => 'ghs_converse'])
            ->push(['token' => 'ghs_framework'])
            ->push(['token' => 'ghs_installation']),
    ]);

    $driver = githubApp();

    expect($driver->installationToken('laravel/converse'))->toBe('ghs_converse')
        ->and($driver->installationToken('laravel/converse', scoped: true))->toBe('ghs_converse')
        ->and($driver->installationToken('laravel/framework'))->toBe('ghs_framework')
        ->and($driver->installationToken('laravel/converse', scoped: false))->toBe('ghs_installation')
        ->and(githubTokenMints())->toBe([
            ['repositories' => ['converse']],
            ['repositories' => ['framework']],
            [],
        ]);
});

it('finds the installation again when a scoped token is refused', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/converse/installation' => Http::sequence()
            ->push(['id' => 678])
            ->push(['id' => 901]),
        'api.github.com/app/installations/678/access_tokens' => Http::response([], 404),
        'api.github.com/app/installations/901/access_tokens' => Http::response(['token' => 'ghs_reinstalled']),
    ]);

    expect(githubApp()->installationToken('laravel/converse'))->toBe('ghs_reinstalled')
        ->and(githubTokenMints())->toBe([
            ['repositories' => ['converse']],
            ['repositories' => ['converse']],
        ]);
});

it('fails for a repository the app is not installed on', function (): void {
    Http::fake([
        'api.github.com/repos/laravel/converse/installation' => Http::response([], 404),
    ]);

    expect(fn (): string => githubApp()->installationToken('laravel/converse'))
        ->toThrow(DriverRequestException::class);
});

it('rejects a repository that is not an owner and a name', function (string $repository): void {
    Http::fake();

    expect(fn (): string => githubApp()->installationToken($repository))
        ->toThrow(InvalidIdentifierException::class, "Invalid GitHub repository [{$repository}].");

    Http::assertNothingSent();
})->with(['converse', 'laravel/converse/issues', '/converse', 'laravel/', '']);

it('keeps a scoped token away from the calls the driver makes', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations/678/access_tokens' => Http::sequence()
            ->push(['token' => 'ghs_converse'])
            ->push(['token' => 'ghs_installation']),
        'api.github.com/repos/*' => Http::response(['id' => 5002]),
    ]);

    $driver = githubApp();

    $driver->installationToken('laravel/converse');
    $driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse/issues/42/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_installation'));
});

it('requests the token from a GitHub Enterprise API when one is configured', function (): void {
    Http::fake([
        'github.example.com/api/v3/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'github.example.com/api/v3/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_enterprise']),
    ]);

    expect(githubApp(['base_url' => 'https://github.example.com/api/v3'])->installationToken('laravel/converse'))->toBe('ghs_enterprise')
        ->and(githubTokenMints())->toBe([['repositories' => ['converse']]]);
});
