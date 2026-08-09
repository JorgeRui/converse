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
php artisan vendor:publish --tag=converse-bots
```

### 2. Configure credentials

`config/converse.php` holds the connection credentials plus the cache store, queue, streaming interval, and `processing.concurrency` defaults, all env-driven (`SLACK_BOT_TOKEN`, `SLACK_SIGNING_SECRET`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `DISCORD_BOT_TOKEN`, `DISCORD_PUBLIC_KEY`, `CONVERSE_DEBOUNCE`, ...). A second Slack connection is one more named entry with `'driver' => 'slack'`.

### 3. Define bots in routes/bots.php

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->agent(SupportAgent::class);
```

`agent()` handles direct messages, mentions, and subscribed follow-ups. Mentions subscribe automatically, a fresh agent is resolved for each event, and explicit message handlers override the fallback. Identified users receive durable Laravel AI memory through `forUser()` once and `continue()` thereafter. Pass a closure for tenant-specific agent construction; its `$user`, `$message`, and `$thread` arguments are injected automatically. Pass `subscribe: false` to disable mention subscriptions.

Bots without an agent may register `onDirectMessage()`, `onMention()`, `onSubscribedMessage()`, `onMessage()`, `onAction()`, `onReaction()`, `onCommand()`, `onModalSubmit()`, and `onModalClose()` handlers. Call `$thread->subscribe()` explicitly before expecting `onSubscribedMessage()` to receive follow-up messages. Use `fallback()` for any event that was not handled by an explicit handler or agent. Reactions accept the `Laravel\Converse\Emoji` enum or a raw string for custom emoji; the enum is normalized to a Slack shortcode or a unicode character per platform, and `$reaction->is()` compares across platforms. Workspace emoji are mapped per platform in the `converse.emoji` config key or with `Emoji::register()`.

Prefer a handler class over closures once a bot has more than a couple of handlers. Generate one with `php artisan make:bot SupportBot`, implement the `Laravel\Converse\Contracts\Handles*` contracts it responds to (`HandlesMentions`, `HandlesDirectMessages`, `HandlesSubscribedMessages`, `HandlesMessages`, `HandlesCommands`, `HandlesActions`, `HandlesReactions`, `HandlesModals`, `HandlesFallback`), and attach it with `->handledBy(SupportBot::class)`. Each `handle*()` method receives a single event object and reaches its thread with `$event->thread()`. The keyed contracts receive every event of their kind, so branch on `$command->command` or `$action->actionId` inside the method; registering a handler by identifier still takes precedence, and `onCommand('/deploy', [DeployBot::class, 'handleCommand'])` accepts a class and method.

Use `->debounce(1500)` to override how long rapid messages are grouped into one turn before the handler runs, or `->debounce(0)` to process each message as soon as it arrives. Message handlers may accept `Laravel\Converse\Concurrency\MessageContext` as a third argument and inspect `$context->skipped`; agents receive the grouped text automatically. Use a shared lock-capable cache store when multiple workers or nodes process messages.

### 4. Point the platform at the webhook

Webhooks are served at `POST /converse/{bot}/{connection}`. Slack and Discord are configured in their dashboards; Telegram via `setWebhook`, or `php artisan converse:poll {bot}` for local development.

A bot may be bound to several different platforms at once. `->connection()` takes one or more configured connection names, and each one is given its own webhook URL, so every request is verified against exactly one set of credentials. The connection segment may be omitted only for bots bound to a single connection. Handlers read the configured name from `$thread->connection()` and the driver type from `$thread->platform()`.

### Modal forms

Slack and Discord open native modals registered with `openModalOnAction($actionId, $modal)` or `openModalOnCommand($command, $modal)`. Build forms with `Modals\Modal` and `TextInput`, `DateInput`, `NumberInput`, `SelectInput`, `RadioSelect`, or Slack-only `ExternalSelect`; options use `SelectOption` and `OptionGroup`. Trigger factories execute synchronously during webhook acknowledgement and may receive `$action`/`$command`, `$event`, and identified `$user`, so keep them fast. Valid `ModalSubmission` and Slack `ModalClosed` events are queued and routed by modal ID.

Slack-only `validateModal($modalId, $validator)` runs inline and returns `ModalResponse::errors([...])`, an errors array, or `null`; invalid submissions are not queued. `ModalResponse` also supports `close()`, `clear()`, `update($modal)`, and `push($modal)`. Dynamic external choices use `onOptionsLoad($inputId, fn (OptionsLoad $event) => [SelectOption::make(...)], modalId: $modalId)`; configure Slack's Options Load URL to the same Converse webhook. Discord supports text, static-select, and native radio inputs but has no server-returned field errors or close event. Telegram has no native modal capability.

## Key APIs

- `$thread->send(string|Card, array $attachments = [])`, `->sendToChannel()`, `->sendEphemeral()`, `->stream($aiStreamOrIterable)`, `->subscribe()`, `->state()`, `->typing()`, `->messages()`, `->user()`, `->isDirectMessage()`
- `$message->attachments` holds `Attachment` objects that download lazily; build outgoing ones with `Attachment::fromStorage()`, `fromPath()`, `fromContent()`, `fromUrl()` and read them with `->contents()` or `->store()`
- `Converse::thread('slack', 'C123', $optionalThread)` resolves a `Thread` outside a handler for jobs, commands, and controllers; `Converse::threadFor($threadId)` reuses a recorded `ThreadId`
- `Converse::sendDirectMessage('slack', $authorOrUserId)` opens a direct conversation and returns its reusable `Thread`; the configured connection is always explicit
- Laravel notifications return `Laravel\Converse\Notifications\ConverseChannel::class` from `via()`, return `string`, `Card`, or `ConverseMessage` from `toConverse()`, and route with either `DirectMessageRoute::make($connection, $recipient)` or an existing `ThreadId`
- `Card::make('Title')->subtitle(...)->image($url, $alt)->text(...)->fields([...])->actions(Button::make('id')->label(...)->value(...)->primary())->fallback(...)` renders native Slack blocks, Discord embeds/rows, and escaped Telegram HTML/keyboards; portable cards allow up to 25 fields/actions, action IDs cannot contain `|`, and `->raw('slack', [...])` is the presentation escape hatch
- `Modal::make('id', 'Title')->inputs(...)`, `openModalOnAction()`, `openModalOnCommand()`, `validateModal()`, `onModalSubmit()`, `onModalClose()`, and `onOptionsLoad()` provide native Slack/Discord forms
- `Converse::resolveUsersUsing(fn (Author $author, string $connection) => User::where('slack_user_id', $author->id)->first())` maps platform authors to app users; the second argument is the Converse connection name
- `Converse::tools()->messages()->send()->react()` provides current-thread-only tools. Mutating tools require approval unless `requireApproval: false` is explicit
- Agent tool approvals are automatic, requester-bound, one-use, expiring, and resumed through Laravel AI durable conversation memory
- `Converse::extend('whatsapp', fn ($app, array $config) => new WhatsAppDriver($config))` for custom drivers
- Drivers extend `Laravel\Converse\Drivers\Driver` (`verify()`, `events()`, `send()`, `edit()`) and opt into platform capabilities with the `Laravel\Converse\Contracts\Supports*` interfaces: `SupportsStreaming`, `SupportsEphemeralMessages`, `SupportsTyping`, `SupportsHistory`, `SupportsReactions`, `SupportsInlineResponses`, `SupportsModals`, `SupportsExternalOptions`, `SupportsPolling`, `SupportsAttachments`, `SupportsDirectMessages`. Each unsupported capability has its own fallback behavior

## Testing

```php
$fake = Converse::fake();

Converse::incoming('support', new Message(...));

$fake->assertSent('Hello!');
$fake->assertDirectMessageSent('slack', 'U1', 'Hello!');
$fake->assertStreamed();
$fake->assertNothingSent();
```

## Anti-Patterns

- Doing slow work in the webhook request; handlers already run on the queue and agent approvals resume from a later interaction.
- Creating database tables for bot state; use `$thread->state()` and subscriptions, which live in the cache.
- Hand-building Block Kit or inline keyboards when the portable `Card` set suffices.
