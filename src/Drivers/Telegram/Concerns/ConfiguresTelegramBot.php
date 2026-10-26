<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram\Concerns;

use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\password;

trait ConfiguresTelegramBot
{
    /** @var array<int, string> */
    protected const array UPDATES = ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction'];

    public function setup(Setup $setup): void
    {
        $telegram = $this->withToken($this->askForToken());
        $username = $telegram->username();
        $url = $setup->webhookUrl();

        $setup->env([
            'bot_token' => $telegram->token('bot_token'),
            'bot_username' => $username,
            'webhook_secret' => $setup->webhookSecret(),
        ]);

        $telegram->api('setWebhook', [
            'url' => $url,
            'secret_token' => $setup->webhookSecret(),
            'allowed_updates' => static::UPDATES,
        ]);

        info("Telegram will deliver messages to [{$url}].");

        outro("@{$username} is ready. Send it a message to try it out.");
    }

    protected function askForToken(): string
    {
        $username = $this->currentUsername();

        if ($username !== null && confirm("Keep using @{$username}?", hint: 'Choose no to connect a different bot.')) {
            return $this->token('bot_token');
        }

        callout('Create your Telegram bot', [
            Element::numberedList([
                'Open '.Element::link('https://t.me/BotFather', '@BotFather').' in Telegram',
                'Send /newbot and choose a name and a username for your bot',
                'Paste the token BotFather replies with below',
            ]),
        ]);

        return password(
            label: 'Bot token',
            placeholder: '123456789:AAH...',
            required: true,
            validate: fn (string $token): ?string => $this->tokenError($token),
            transform: fn (string $token): string => trim($token),
        );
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

    protected function tokenError(string $token): ?string
    {
        if (preg_match('/^\d+:[\w-]+$/', $token) !== 1) {
            return 'A bot token looks like [123456789:AAH...]. Copy it again from BotFather.';
        }

        try {
            $this->withToken($token)->username();
        } catch (DriverRequestException) {
            return 'Telegram did not accept this token. Copy it again from BotFather.';
        }

        return null;
    }

    protected function username(): string
    {
        return (string) ($this->api('getMe', [])['username'] ?? '');
    }

    protected function withToken(string $token): static
    {
        return new static(['bot_token' => $token] + $this->config);
    }
}
