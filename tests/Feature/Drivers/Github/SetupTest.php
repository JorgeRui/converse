<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Converse\Drivers\Github\ManifestServer;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MessageHandler;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.name', 'Acme');
    config()->set('app.url', 'https://bots.example.com');
    config()->set('converse.connections.github.app_id');
    config()->set('converse.connections.github.private_key');

    Process::fake([
        "*'user/orgs'*" => Process::result(output: "laravel\nacme\n"),
        "*'user'*" => Process::result(output: "taylor\n"),
    ]);

    Converse::bot('support', MessageHandler::class)->connection('github');
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);

    Str::createRandomStringsNormally();
});

/**
 * @param  array<string, string>|null  $query
 */
function fakeBrowser(?array $query = ['code' => 'abc']): stdClass
{
    app()->instance(ManifestServer::class, $server = new ManifestServer);

    Str::createRandomStringsUsing(fn (int $length): string => str_repeat('s', $length));

    Sleep::fake(syncWithCarbon: true);

    $browser = new stdClass;
    $browser->url = $server->url().'/'.str_repeat('s', 40);
    $browser->page = browse($browser->url);

    if ($query !== null) {
        browse($browser->url.'?'.http_build_query($query));
    }

    return $browser;
}

/**
 * @return resource
 */
function browse(string $url): mixed
{
    $client = stream_socket_client('tcp://'.parse_url($url, PHP_URL_HOST).':'.parse_url($url, PHP_URL_PORT));

    fwrite($client, 'GET '.Str::after($url, (string) parse_url($url, PHP_URL_PORT))." HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");

    return $client;
}

/**
 * @param  resource  $client
 */
function responseTo(mixed $client): ?string
{
    stream_set_blocking($client, false);

    return stream_get_contents($client) ?: null;
}

/**
 * @param  array<string, mixed>  $responses
 */
function fakeGithub(array $responses = []): void
{
    Http::fake($responses + [
        '*/app-manifests/abc/conversions' => Http::response([
            'id' => 42,
            'slug' => 'acme-support',
            'name' => 'Acme Support',
            'pem' => githubPrivateKey(),
            'webhook_secret' => 'hook-secret',
            'client_id' => 'Iv1.acme',
            'client_secret' => 'acme-client-secret',
            'html_url' => 'https://github.com/apps/acme-support',
        ], 201),
        '*/app' => Http::response(['name' => 'Acme Support', 'slug' => 'acme-support']),
        '*' => Http::response(),
    ]);
}

it('creates a github app from a manifest', function (): void {
    $browser = fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain($browser->url)
        ->expectsOutputToContain('https://github.com/apps/acme-support/installations/new')
        ->assertSuccessful();

    $page = (string) responseTo($browser->page);
    $manifest = json_decode(html_entity_decode(Str::betweenFirst($page, 'value="', '"')), true);

    expect($page)->toContain('action="https://github.com/settings/apps/new?state=')
        ->and($manifest)->toMatchArray([
            'name' => 'Acme Support',
            'url' => 'https://bots.example.com',
            'hook_attributes' => ['url' => 'https://bots.example.com/converse/support/github', 'active' => true],
            'redirect_url' => $browser->url,
            'callback_urls' => ['https://bots.example.com/converse/accounts/github/callback'],
            'public' => false,
        ])
        ->and(Dotenv::parse(File::get($this->environment.'/.env')))->toMatchArray([
            'GITHUB_APP_ID' => '42',
            'GITHUB_PRIVATE_KEY' => Str::replace("\n", '\n', trim(githubPrivateKey())),
            'GITHUB_WEBHOOK_SECRET' => 'hook-secret',
            'GITHUB_CLIENT_ID' => 'Iv1.acme',
            'GITHUB_CLIENT_SECRET' => 'acme-client-secret',
        ])
        ->and(@stream_socket_client('tcp://'.parse_url($browser->url, PHP_URL_HOST).':'.parse_url($browser->url, PHP_URL_PORT)))->toBeFalse();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.github.com/app-manifests/abc/conversions'
        && $request->method() === 'POST'
        && $request->body() === ''
        && ! $request->hasHeader('Authorization'));
});

it('creates the app on the personal account when the signed in login is chosen', function (): void {
    $browser = fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', 'taylor')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(responseTo($browser->page))->toContain('action="https://github.com/settings/apps/new?state=');

    Process::assertRan(fn ($process): bool => $process->command === ['gh', 'api', 'user', '--jq', '.login', '--hostname', 'github.com']);
});

it('creates the app for an organization on github enterprise server', function (): void {
    config()->set('converse.connections.github.base_url', 'https://ghe.example.com/api/v3');

    $browser = fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', 'laravel')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(responseTo($browser->page))->toContain('action="https://ghe.example.com/organizations/laravel/settings/apps/new?state=');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://ghe.example.com/api/v3/app-manifests/abc/conversions');
});

it('refuses a callback github did not send', function (?array $query): void {
    fakeBrowser($query);

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('GitHub did not create the app. Run the command again.')
        ->assertFailed();

    Http::assertNothingSent();
})->with([
    'no callback' => [null],
    'no code' => [[]],
    'malformed code' => [['code' => '../app']],
]);

it('refuses a callback that arrives after five minutes', function (): void {
    $browser = fakeBrowser(null);

    fakeGithub();

    Sleep::whenFakingSleep(function () use ($browser): void {
        $this->travel(5)->minutes();

        browse($browser->url.'?code=abc');
    });

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('GitHub did not create the app. Run the command again.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('only answers requests for the state it is waiting on', function (): void {
    $browser = fakeBrowser(null);

    $otherState = browse(Str::beforeLast($browser->url, '/').'/'.str_repeat('x', 40).'?code=abc');
    $favicon = browse(Str::beforeLast($browser->url, '/').'/favicon.ico');
    $callback = browse($browser->url.'?code=abc');

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(responseTo($otherState))->toStartWith('HTTP/1.1 404 Not Found')
        ->and(responseTo($favicon))->toStartWith('HTTP/1.1 404 Not Found')
        ->and(responseTo($callback))->toStartWith('HTTP/1.1 200 OK')->toContain('Your GitHub App is ready');
});

it('leaves connections the browser opens ahead of a request unanswered', function (): void {
    $browser = fakeBrowser(null);

    $address = 'tcp://'.parse_url($browser->url, PHP_URL_HOST).':'.parse_url($browser->url, PHP_URL_PORT);
    $preconnect = stream_socket_client($address);
    fclose(stream_socket_client($address));
    $callback = browse($browser->url.'?code=abc');

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(responseTo($preconnect))->toBeNull()
        ->and(responseTo($callback))->toStartWith('HTTP/1.1 200 OK')->toContain('Your GitHub App is ready');
});

it('refuses to create an app it could not save', function (): void {
    File::chmod($this->environment.'/.env', 0444);

    $browser = fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsOutputToContain('Cannot write to [')
        ->assertFailed();

    expect(responseTo($browser->page))->toBeNull();

    Http::assertNothingSent();
});

it('reports a manifest github rejects', function (): void {
    fakeBrowser();

    fakeGithub(['*/app-manifests/abc/conversions' => Http::response(['message' => 'Name is already taken'], 422)]);

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('GitHub API call [POST app-manifests/abc/conversions] failed with status [422] and error [Name is already taken].')
        ->assertFailed();
});

it('points the existing github app at the new url without touching its credentials', function (): void {
    config()->set('converse.connections.github.app_id', '42');
    config()->set('converse.connections.github.private_key', githubPrivateKey());
    config()->set('converse.connections.github.webhook_secret', 'existing-secret');
    config()->set('converse.connections.github.client_id', 'Iv1.acme');
    config()->set('converse.connections.github.client_secret', 'acme-client-secret');

    File::append($this->environment.'/.env', 'GITHUB_PRIVATE_KEY="'.githubPrivateKey()."\"\nGITHUB_WEBHOOK_SECRET=existing-secret\n");

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsConfirmation('Continue setup with Acme Support?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://tunnel.example.com')
        ->doesntExpectOutputToContain('Saved')
        ->doesntExpectOutputToContain('To link accounts')
        ->expectsOutputToContain('Mention @acme-support in an issue to try it.')
        ->assertSuccessful();

    expect(Dotenv::parse(File::get($this->environment.'/.env')))->toMatchArray([
        'GITHUB_PRIVATE_KEY' => githubPrivateKey(),
        'GITHUB_WEBHOOK_SECRET' => 'existing-secret',
    ]);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.github.com/app/hook/config'
        && $request->method() === 'PATCH'
        && $request->data() === ['url' => 'https://tunnel.example.com/converse/support/github', 'content_type' => 'json', 'secret' => 'existing-secret']);
});

it('saves a webhook secret for an existing app that has none', function (): void {
    config()->set('converse.connections.github.client_id', 'Iv1.acme');
    config()->set('converse.connections.github.app_id', '42');
    config()->set('converse.connections.github.private_key', githubPrivateKey());
    config()->set('converse.connections.github.webhook_secret');

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsConfirmation('Continue setup with Acme Support?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://tunnel.example.com')
        ->expectsOutputToContain('To link accounts, set GITHUB_CLIENT_ID')
        ->assertSuccessful();

    $secret = Dotenv::parse(File::get($this->environment.'/.env'))['GITHUB_WEBHOOK_SECRET'];

    expect($secret)->toHaveLength(64);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.github.com/app/hook/config' && $request['secret'] === $secret);
});

it('creates a new app when the configured key no longer works', function (): void {
    config()->set('converse.connections.github.app_id', '42');
    config()->set('converse.connections.github.private_key', 'not-a-key');

    fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), 'app-manifests/abc/conversions'));
});

it('replaces a private key that spans several lines', function (): void {
    config()->set('converse.connections.github.app_id', '7');
    config()->set('converse.connections.github.private_key', 'not-a-key');

    File::append($this->environment.'/.env', "GITHUB_APP_ID=7\nGITHUB_PRIVATE_KEY=\"-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEAx\n-----END RSA PRIVATE KEY-----\"\nGITHUB_WEBHOOK_SECRET=old\n");

    fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(Dotenv::parse(File::get($this->environment.'/.env')))->toMatchArray([
        'GITHUB_APP_ID' => '42',
        'GITHUB_PRIVATE_KEY' => Str::replace("\n", '\n', trim(githubPrivateKey())),
        'GITHUB_WEBHOOK_SECRET' => 'hook-secret',
    ])->and(File::get($this->environment.'/.env'))->not->toContain('MIIEpAIBAAKCAQEAx');
});

it('creates the app on github enterprise cloud with data residency', function (): void {
    config()->set('converse.connections.github.base_url', 'https://api.acme.ghe.com');

    $browser = fakeBrowser();

    fakeGithub();

    $this->artisan('converse:setup', ['connection' => 'github'])
        ->expectsQuestion('Which account should own the GitHub App?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(responseTo($browser->page))->toContain('action="https://acme.ghe.com/settings/apps/new?state=');
});
