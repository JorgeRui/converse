---
name: converse
description: >
  Install, configure, and apply the Laravel Converse package to connect AI agents to Slack, Telegram, and Discord in Laravel applications.
license: MIT
metadata:
  author: laravel
---

# Laravel Converse

Use this skill when a Laravel application needs to integrate the `laravel/converse` package: chat bots on Slack, Telegram, or Discord, optionally powered by `laravel/ai` agents.

## Primary Goal

- apply the package's public API in the smallest correct way

## Workflow

### 1. Install and publish

```bash
composer require laravel/converse
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-routes
```

### 2. Configure credentials

`config/converse.php` holds the connection credentials plus the cache store, queue, and streaming interval, all env-driven (`SLACK_BOT_TOKEN`, `SLACK_SIGNING_SECRET`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `DISCORD_BOT_TOKEN`, `DISCORD_PUBLIC_KEY`, ...). A second Slack connection is one more named entry with `'driver' => 'slack'`.

### 3. Define bots in routes/converse.php

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->agent(SupportAgent::class);
```

`agent()` handles direct messages, mentions, and subscribed follow-ups. Mentions subscribe automatically, a fresh agent is resolved for each event, and explicit message handlers override the fallback. Identified users receive durable Laravel AI memory through `forUser()` once and `continue()` thereafter. Pass a closure for tenant-specific agent construction or `subscribe: false` to disable mention subscriptions.

Bots without an agent may register `onDirectMessage()`, `onMention()`, `onSubscribedMessage()`, `onMessage()`, `onAction()`, `onReaction()`, and `onCommand()` handlers. Call `$conversation->subscribe()` explicitly before expecting `onSubscribedMessage()` to receive follow-up messages. Use `fallback()` for any message, action, reaction, or command that was not handled by an explicit handler or agent.

### 4. Point the platform at the webhook

Webhooks are served at `POST /converse/{bot}`. Slack and Discord are configured in their dashboards; Telegram via `setWebhook`, or `php artisan converse:poll {bot}` for local development.

A bot may be bound to several different platforms at once. `->connection()` takes one or more configured connection names. Different platforms may share `/converse/{bot}` because Converse identifies them from request signatures or payloads. Multiple connections for the same platform and connections that cannot identify their platform should use `POST /converse/{bot}/{connection}`. Handlers read the configured name from `$conversation->connection()` and the driver type from `$conversation->platform()`.

## Key APIs

- `$conversation->send(string|Card)`, `->stream($aiStreamOrIterable)`, `->sendEphemeral()`, `->subscribe()`, `->state()`, `->typing()`, `->messages()`, `->user()`
- `Card::make('Title')->text(...)->fields([...])->actions(Button::make('id')->label(...)->value(...)->primary())->fallback(...)`, with `->raw('slack', [...])` escape hatches
- `Converse::identifyUsing(fn (Author $author, string $driver) => User::where(...)->first())` maps platform authors to app users
- `Converse::tools()->messages()->send()->react()` provides current-conversation-only tools. Mutating tools require approval unless `requireApproval: false` is explicit
- Agent tool approvals are automatic, requester-bound, one-use, expiring, and resumed through Laravel AI durable conversation memory
- `Converse::extend('whatsapp', fn ($app, array $config) => new WhatsAppDriver($config))` for custom drivers
- Drivers extend `Laravel\Converse\Drivers\Driver` (`verify()`, `events()`, `send()`, `edit()`) and opt into platform capabilities with the `Laravel\Converse\Contracts\Supports*` interfaces: `SupportsStreaming`, `SupportsEphemeralMessages`, `SupportsTyping`, `SupportsHistory`, `SupportsReactions`, `SupportsInlineResponses`, `SupportsPolling`. Each unsupported capability has its own fallback behavior

## Testing

```php
$fake = Converse::fake();

Converse::incoming('support', new Message(...));

$fake->assertSent('Hello!');
$fake->assertStreamed();
$fake->assertNothingSent();
```

## Anti-Patterns

- Doing slow work in the webhook request; handlers already run on the queue and agent approvals resume from a later interaction.
- Creating database tables for bot state; use `$conversation->state()` and subscriptions, which live in the cache.
- Hand-building Block Kit or inline keyboards when the portable `Card` set suffices.
