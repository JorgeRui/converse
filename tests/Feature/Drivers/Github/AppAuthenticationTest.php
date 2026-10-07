<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function githubJwtClaims(Request $request): ?array
{
    [$header, $claims, $signature] = explode('.', Str::after($request->header('Authorization')[0], 'Bearer '));
    $decode = fn (string $value): string => base64_decode(strtr($value, '-_', '+/'));

    return openssl_verify($header.'.'.$claims, $decode($signature), githubPublicKey(), OPENSSL_ALGO_SHA256) === 1
        ? json_decode($decode($claims), true)
        : null;
}

it('mints an installation token with a signed app token and reuses it', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_installation']),
        'api.github.com/repos/*' => Http::response(['id' => 5002]),
    ]);

    $driver = githubApp(['private_key' => Str::replace("\n", '\n', githubPrivateKey())]);
    $thread = new Thread('github', 'laravel/converse', '42');

    $driver->sendMessage($thread, 'First');
    $driver->sendMessage($thread, 'Second');

    $requests = Http::recorded()->map(fn (array $exchange): Request => $exchange[0]);
    $claims = githubJwtClaims($requests[0]);

    expect($requests)->toHaveCount(4)
        ->and($claims['iss'])->toBe('12345')
        ->and($claims['exp'] - $claims['iat'])->toBe(600)
        ->and(githubJwtClaims($requests[1]))->not->toBeNull()
        ->and($requests[2]->hasHeader('Authorization', 'Bearer ghs_installation'))->toBeTrue()
        ->and($requests[3]->hasHeader('Authorization', 'Bearer ghs_installation'))->toBeTrue();
});

it('finds the installation of each repository when none is configured', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/repos/laravel/converse/installation' => Http::response(['id' => 678]),
        'api.github.com/app/installations?per_page=1' => Http::response([['id' => 901]]),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_laravel']),
        'api.github.com/app/installations/901/access_tokens' => Http::response(['token' => 'ghs_any']),
        'api.github.com/repos/laravel/converse/issues/42/comments' => Http::response(['id' => 5002]),
        'api.github.com/users/janedoe' => Http::response(['login' => 'janedoe']),
    ]);

    $driver = githubApp();

    $driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello');
    $driver->getUser('janedoe');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse/issues/42/comments'
        && $request->hasHeader('Authorization', 'Bearer ghs_laravel'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/users/janedoe'
        && $request->hasHeader('Authorization', 'Bearer ghs_any'));
});

it('remembers the installation a webhook delivery names', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_laravel']),
        'api.github.com/repos/laravel/converse/issues/42/comments' => Http::response(['id' => 5002]),
    ]);

    $driver = githubApp();

    iterator_to_array($driver->events([...payload('github/issue_comment'), 'installation' => ['id' => 678]]));
    $driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello');

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/installation'));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer ghs_laravel'));
});

it('refuses to sign with an invalid private key', function (): void {
    Http::fake();

    expect(fn (): SentMessage => githubApp(['private_key' => 'nope'])->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Hello'))
        ->toThrow(DriverException::class, 'Unable to sign the GitHub App token.');
});

it('refuses to work for an app that is not installed', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/app/installations*' => Http::response([]),
    ]);

    expect(fn (): ?User => githubApp()->getUser('janedoe'))
        ->toThrow(DriverException::class, 'The GitHub App is not installed on any account.');
});

it('refuses an installation that issues no access token', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/app/installations?per_page=1' => Http::response([['id' => 678]]),
        'api.github.com/app/installations/678/access_tokens' => Http::response([]),
    ]);

    expect(fn (): ?User => githubApp()->getUser('janedoe'))
        ->toThrow(DriverException::class, 'GitHub did not issue an access token for the installation [678].');
});

it('reads the private key from a file', function (): void {
    Http::fake([
        'api.github.com/app' => Http::response(['slug' => 'converse']),
        'api.github.com/app/installations?per_page=1' => Http::response([['id' => 678]]),
        'api.github.com/app/installations/678/access_tokens' => Http::response(['token' => 'ghs_installation']),
        'api.github.com/users/*' => Http::response(['login' => 'janedoe']),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'github-app');
    file_put_contents($path, githubPrivateKey());

    githubApp(['private_key' => 'file://'.$path])->getUser('janedoe');

    unlink($path);

    expect(githubJwtClaims(Http::recorded()[0][0]))->not->toBeNull();
});
