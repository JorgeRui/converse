<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Concerns;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Concerns\Colors;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\spin;

trait ConfiguresSlackApp
{
    use Colors;

    /** @var array<int, string> */
    protected const array SCOPES = [
        'app_mentions:read',
        'assistant:write',
        'channels:history',
        'channels:read',
        'chat:write',
        'chat:write.public',
        'commands',
        'files:read',
        'files:write',
        'groups:history',
        'groups:read',
        'im:history',
        'im:read',
        'im:write',
        'mpim:history',
        'mpim:read',
        'reactions:read',
        'reactions:write',
        'users:read',
    ];

    /** @var array<int, string> */
    protected const array EVENTS = [
        'app_mention',
        'message.channels',
        'message.groups',
        'message.im',
        'message.mpim',
        'reaction_added',
        'reaction_removed',
    ];

    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return ['Permission to install apps in a Slack workspace'];
    }

    public function setup(Setup $setup): void
    {
        $identity = $this->identity();

        if ($identity !== null) {
            info("<comment>@{$identity['user']}</comment> <info>is already configured in {$identity['team']}.</info>");
        }

        $keep = $identity !== null && confirm("Continue setup with @{$identity['user']}?", hint: 'Choose no to create a new app.');
        $configuration = $this->withConfig(['bot_token' => $this->askForConfigurationToken($setup->bot()->name())]);

        if ($keep) {
            $slack = $this;
            $manifest = (array) $configuration->api('apps.manifest.export', ['app_id' => $identity['app_id']], true)['manifest'];
            $secret = $this->token('webhook_secret') ?: $this->askForSigningSecret($identity['app_id']);
        } else {
            $manifest = $this->manifest($setup->bot()->name());

            if (! confirm("Create the {$manifest['display_information']['name']} app in your Slack workspace?")) {
                info('No changes were made.');

                return;
            }

            $created = $configuration->api('apps.manifest.create', ['manifest' => json_encode(Arr::except($manifest, 'settings'))], true);
            $secret = (string) Arr::get($created, 'credentials.signing_secret');
            $slack = $this->withConfig(['bot_token' => $this->askForBotToken((string) $created['app_id'])]);
            $identity = $slack->identity() ?? throw new DriverException('Slack rejected this token.');
        }

        $url = $setup->webhookUrl();

        $setup->writeEnvironment(['bot_token' => $slack->token('bot_token'), 'webhook_secret' => $secret]);

        spin(fn (): array => $configuration->api('apps.manifest.update', [
            'app_id' => $identity['app_id'],
            'manifest' => json_encode($this->withUrl($manifest, $url)),
        ], true), 'Verifying your webhook with Slack...');

        $setup->finish("@{$identity['user']} is ready in {$identity['team']}", "Send @{$identity['user']} a message to try it.");
    }

    /**
     * @return array{user: string, team: string, app_id: string}|null
     */
    protected function identity(): ?array
    {
        if ($this->token('bot_token') === '') {
            return null;
        }

        try {
            $identity = $this->api('auth.test', [], true);
            $bot = $this->api('bots.info', ['bot' => $identity['bot_id'] ?? ''], true);
        } catch (HttpClientException|ConverseException) {
            return null;
        }

        return [
            'user' => (string) ($identity['user'] ?? ''),
            'team' => (string) ($identity['team'] ?? ''),
            'app_id' => (string) Arr::get($bot, 'bot.app_id'),
        ];
    }

    protected function askForConfigurationToken(string $name): string
    {
        callout('Generate a Slack configuration token', [
            Element::numberedList([
                'Open '.Element::link('https://api.slack.com/apps'),
                'Under '.$this->cyan('Your App Configuration Tokens').', click '.$this->cyan('Generate Token'),
                'Paste the access token below (it is used once and never saved)',
            ]),
        ]);

        while (true) {
            $token = password(
                label: 'What is your app configuration token?',
                placeholder: 'xoxe.xoxp-...',
                required: true,
                validate: fn (string $token): ?string => Str::startsWith(trim($token), 'xoxe.') ? null : 'Paste the access token starting with [xoxe.], not the refresh token.',
                transform: fn (string $token): string => trim($token),
            );

            try {
                $this->withConfig(['bot_token' => $token])->api('apps.manifest.validate', ['manifest' => json_encode(Arr::except($this->manifest($name), 'settings'))], true);

                return $token;
            } catch (HttpClientException|ConverseException) {
                error('Slack rejected this token. Configuration tokens expire after 12 hours.');
            }
        }
    }

    protected function askForBotToken(string $appId): string
    {
        callout('Install your Slack app', [
            Element::numberedList([
                'Open '.Element::link("https://api.slack.com/apps/{$appId}/install-on-team", 'the app page').' and install the app',
                'Paste the '.$this->cyan('Bot User OAuth Token').' below',
            ]),
        ]);

        while (true) {
            $token = password(
                label: 'What is your bot token?',
                placeholder: 'xoxb-...',
                required: true,
                validate: fn (string $token): ?string => Str::startsWith(trim($token), 'xoxb-') ? null : 'A bot token starts with [xoxb-].',
                transform: fn (string $token): string => trim($token),
            );

            if ($this->withConfig(['bot_token' => $token])->identity() !== null) {
                return $token;
            }

            error('Slack rejected this token.');
        }
    }

    protected function askForSigningSecret(string $appId): string
    {
        callout('Copy your signing secret', [
            Element::numberedList([
                'Open '.Element::link("https://api.slack.com/apps/{$appId}/general", 'Basic Information'),
                'Show the '.$this->cyan('Signing Secret').' and paste it below',
            ]),
        ]);

        return password(
            label: 'What is your signing secret?',
            required: true,
            validate: fn (string $secret): ?string => preg_match('/^[a-f0-9]{32}$/', $secret) === 1 ? null : 'A signing secret is 32 hexadecimal characters.',
            transform: fn (string $secret): string => trim($secret),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function manifest(string $name): array
    {
        return [
            'display_information' => ['name' => Str::limit(Str::headline($name), 35, '')],
            'features' => [
                'app_home' => ['home_tab_enabled' => false, 'messages_tab_enabled' => true, 'messages_tab_read_only_enabled' => false],
                'bot_user' => ['display_name' => Str::limit(Str::slug($name), 80, ''), 'always_online' => true],
                'agent_view' => ['agent_description' => 'The '.Str::headline($name).' bot.'],
            ],
            'oauth_config' => ['scopes' => ['bot' => static::SCOPES]],
            'settings' => [
                'event_subscriptions' => ['bot_events' => static::EVENTS],
                'interactivity' => ['is_enabled' => true],
                'org_deploy_enabled' => false,
                'socket_mode_enabled' => false,
                'token_rotation_enabled' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    protected function withUrl(array $manifest, string $url): array
    {
        data_fill($manifest, 'settings.event_subscriptions.bot_events', static::EVENTS);
        data_fill($manifest, 'settings.interactivity.is_enabled', true);
        data_set($manifest, 'settings.event_subscriptions.request_url', $url);
        data_set($manifest, 'settings.interactivity.request_url', $url);

        if (Arr::has($manifest, 'features.slash_commands')) {
            data_set($manifest, 'features.slash_commands.*.url', $url);
        }

        return $manifest;
    }
}
