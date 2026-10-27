<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram\Concerns;

use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;

trait ConfiguresTelegramBot
{
    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'Telegram account',
        ];
    }

    public function setup(Setup $setup): void
    {
        $current = $this->currentUsername();

        if ($current !== null) {
            info("It looks like <comment>@{$current}</comment> <info>is already configured.</info>");
        }

        $telegram = $current !== null && confirm("Continue setup with @{$current}?", hint: 'Choose no to connect a different bot.')
            ? $this
            : $this->withConfig(['bot_token' => $this->askForToken()]);
        $username = $telegram->username();
        $url = $setup->webhookUrl();

        $setup->writeEnvironment([
            'bot_token' => $telegram->token('bot_token'),
            'bot_username' => $username,
            'webhook_secret' => $setup->webhookSecret(),
        ]);

        $telegram->api('setWebhook', [
            'url' => $url,
            'secret_token' => $setup->webhookSecret(),
            'allowed_updates' => static::UPDATES,
        ]);

        $setup->finish("@{$username} is ready", [
            'Send it a message to try it:',
            Element::link('https://t.me/'.$username),
        ]);
    }

    protected function askForToken(): string
    {
        callout('Create your Telegram bot', [
            Element::numberedList([
                'Message '.Element::link('https://t.me/BotFather?text='.urlencode('/newbot'), '@BotFather').' in Telegram',
                'Send `/newbot`',
                'Choose a name and username',
                'BotFather will reply with a token, paste it below',
            ]),
        ]);

        while (true) {
            $token = password(
                label: 'Token',
                placeholder: '123456789:AAH...',
                required: true,
                validate: fn (string $token): ?string => preg_match('/^\d+:[\w-]+$/', trim($token)) === 1
                    ? null
                    : 'A bot token looks like [123456789:AAH...].',
                transform: fn (string $token): string => trim($token),
                hint: 'Telegram token from BotFather',
            );

            try {
                $this->withConfig(['bot_token' => $token])->username();

                return $token;
            } catch (DriverRequestException) {
                error('Telegram rejected this token.');
            }
        }
    }

    protected function currentUsername(): ?string
    {
        if ($this->token('bot_token') === '') {
            return null;
        }

        try {
            return $this->username();
        } catch (DriverRequestException) {
            return null;
        }
    }

    protected function username(): string
    {
        return (string) ($this->api('getMe', [])['username'] ?? '');
    }
}
