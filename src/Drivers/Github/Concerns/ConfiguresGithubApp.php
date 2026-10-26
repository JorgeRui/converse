<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Converse\Support\CallbackServer;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

trait ConfiguresGithubApp
{
    public function setup(Setup $setup): void
    {
        $app = $this->currentApp();

        if ($app !== null && confirm("Keep using the {$app['name']} GitHub App?", hint: 'Choose no to create a new GitHub App.')) {
            $this->repoint($setup, $app);

            return;
        }

        $created = $this->createApp($setup, $setup->webhookUrl());

        $setup->env([
            'app_id' => (string) $created['id'],
            'private_key' => Str::replace("\n", '\n', trim((string) $created['pem'])),
            'webhook_secret' => (string) $created['webhook_secret'],
        ]);

        callout('Install your GitHub App', [
            Element::numberedList([
                'Open '.Element::link("{$created['html_url']}/installations/new", 'the install page').' and choose where to install '.$created['name'],
                'Pick the repositories your bot should answer in',
            ]),
        ]);

        outro("{$created['name']} is ready. Install it, then mention @{$created['slug']} in an issue to try it out.");
    }

    /**
     * @param  array{name: string, slug: string}  $app
     */
    protected function repoint(Setup $setup, array $app): void
    {
        $url = $setup->webhookUrl();

        if ($this->token('webhook_secret') === '') {
            $setup->env(['webhook_secret' => $setup->webhookSecret()]);
        }

        $this->sendAsApp('PATCH', 'app/hook/config', ['url' => $url, 'content_type' => 'json', 'secret' => $setup->webhookSecret()]);

        info("GitHub will deliver events to [{$url}].");

        outro("{$app['name']} is ready. Mention @{$app['slug']} in an issue to try it out.");
    }

    /**
     * @return array{name: string, slug: string}|null
     */
    protected function currentApp(): ?array
    {
        if ($this->token('app_id') === '' || $this->token('private_key') === '') {
            return null;
        }

        try {
            $app = $this->sendAsApp('GET', 'app');
        } catch (DriverException|ConnectionException) {
            return null;
        }

        return ['name' => (string) $app->json('name'), 'slug' => (string) $app->json('slug')];
    }

    /**
     * @return array<string, mixed>
     */
    protected function createApp(Setup $setup, string $url): array
    {
        $owner = text(
            label: 'Which organization should own the GitHub App?',
            placeholder: 'laravel',
            hint: 'Leave it empty to create the app on your personal account.',
            transform: fn (string $owner): string => trim($owner),
        );

        $server = app(CallbackServer::class);
        $state = Str::random(32);

        callout('Create your GitHub App', [
            Element::numberedList([
                'Open '.Element::link($server->url(), 'this page').' to continue on GitHub',
                'Review the name and choose Create GitHub App',
            ]),
        ]);

        $query = spin(fn (): ?array => $server->await(
            $this->manifestPage($setup->bot()->name(), $url, $owner, $server->url().'/callback', $state),
            '<p>Your GitHub App is ready. You may close this tab and return to your terminal.</p>',
        ), 'Waiting for GitHub...');

        if ($query === null || ($query['state'] ?? null) !== $state || ! is_string($query['code'] ?? null)) {
            throw new DriverException('GitHub did not create the app. Run the command again to retry.');
        }

        try {
            $created = (array) Http::withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => static::API_VERSION])
                ->send('POST', $this->url("app-manifests/{$query['code']}/conversions"))
                ->throw()
                ->json();
        } catch (RequestException $requestException) {
            throw $this->rejected('POST', 'app-manifests/{code}/conversions', $requestException);
        }

        info("Created the {$created['name']} GitHub App.");

        return $created;
    }

    protected function manifestPage(string $bot, string $url, string $owner, string $callback, string $state): string
    {
        $manifest = (string) json_encode([
            'name' => Str::limit(config('app.name').' '.Str::headline($bot), 34, ''),
            'url' => Str::before($url, '/converse/'),
            'hook_attributes' => ['url' => $url, 'active' => true],
            'redirect_url' => $callback,
            'public' => false,
            'default_permissions' => ['issues' => 'write', 'pull_requests' => 'write', 'metadata' => 'read'],
            'default_events' => ['issues', 'issue_comment', 'pull_request', 'pull_request_review_comment'],
        ]);

        $action = $this->webUrl($owner === '' ? 'settings/apps/new' : "organizations/{$owner}/settings/apps/new").'?state='.$state;

        return '<form method="post" action="'.e($action).'"><input type="hidden" name="manifest" value="'.e($manifest).'"></form>'
            .'<script>document.forms[0].submit()</script>';
    }

    protected function webUrl(string $path): string
    {
        $api = Str::rtrim((string) ($this->config['base_url'] ?? static::BASE_URL), '/');

        return ($api === static::BASE_URL ? 'https://github.com' : Str::beforeLast($api, '/api/v3')).'/'.$path;
    }
}
