<p align="center"><img src="/art/logo.svg" alt="Laravel Converse Logo"></p>

<p align="center">
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/dt/laravel/converse" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/v/laravel/converse" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/l/laravel/converse" alt="License"></a>
</p>

## Introduction

Laravel Converse provides an expressive, Laravel-native API for building bots on Slack, Telegram, and WhatsApp. It normalizes supported platform webhooks into message, action, reaction, and command objects, while outgoing messages may use plain text, Markdown, or portable cards.

Bots respond through handler classes, while agent-driven bots answer through an optional [Laravel AI SDK](https://github.com/laravel/ai) agent. Converse verifies incoming webhooks, dispatches their processing to your queue, serializes work within each thread, and persists every conversation in your database: threads, the full message transcript in both directions, subscriptions, and thread meta all survive cache flushes and restarts. The cache handles coordination and expiring values such as locks, deduplication markers, action callbacks, and approvals.

## Installation

Converse requires PHP 8.4 and Laravel 13. You may install it using Composer:

```bash
composer require laravel/converse
```

The service provider is discovered automatically. Next, publish the migrations, configuration, and bot registration files:

```bash
php artisan vendor:publish --tag=converse-migrations
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-bots
```

These commands copy the Converse migrations into `database/migrations` and create `config/converse.php` and `routes/bot.php` in your application. The package never loads its own migrations, so the published copies are yours to customize before running them:

```bash
php artisan migrate
```

## Configuration

Converse includes named connections for Slack, Telegram, and WhatsApp. Add the credentials for the platforms your application uses to its environment file:

```ini
SLACK_BOT_TOKEN=xoxb-...
SLACK_WEBHOOK_SECRET=...

TELEGRAM_BOT_TOKEN=...
TELEGRAM_BOT_USERNAME=...
TELEGRAM_WEBHOOK_SECRET=...

WHATSAPP_ACCESS_TOKEN=...
WHATSAPP_APP_SECRET=...
WHATSAPP_WEBHOOK_SECRET=...
WHATSAPP_PHONE_NUMBER_ID=...
WHATSAPP_API_VERSION=v25.0
```

Each entry in `converse.connections` is a named connection. You may define multiple connections using the same driver when a bot serves more than one workspace or account:

```php
'connections' => [
    'slack' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_BOT_TOKEN'),
        'webhook_secret' => env('SLACK_WEBHOOK_SECRET'),
    ],

    'slack-hr' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_HR_BOT_TOKEN'),
        'webhook_secret' => env('SLACK_HR_WEBHOOK_SECRET'),
    ],
],
```

Converse does not have a default connection. Bots and outbound operations always identify a connection by name.

Every connection verifies its inbound webhooks against its `webhook_secret`. Slack issues that value as the signing secret of your Slack application, so it must be copied from there. Telegram and WhatsApp accept a secret that you choose instead, and the `converse:webhook-secret` Artisan command generates one into your environment file:

```bash
php artisan converse:webhook-secret telegram
```

The variable is named after the connection, so `telegram` writes `TELEGRAM_WEBHOOK_SECRET` and `telegram-hr` writes `TELEGRAM_HR_WEBHOOK_SECRET`. Pass `--env` to write a different variable, or `--show` to print a secret without changing any file. Generating a new secret for a webhook that is already registered requires registering it again, and a connection with no secret rejects every inbound request.

The remaining configuration options control package infrastructure and processing behavior:

| Configuration | Environment Variable | Default |
| --- | --- | --- |
| `cache.store` | `CONVERSE_CACHE_STORE` | Application cache store |
| `storage.connection` | `CONVERSE_DB_CONNECTION` | Application database connection |
| `storage.retention` | `CONVERSE_STORAGE_RETENTION` | `60` days |
| `queue.connection` | `CONVERSE_QUEUE_CONNECTION` | Application queue connection |
| `queue.name` | `CONVERSE_QUEUE_NAME` | Application queue |
| `processing.debounce` | `CONVERSE_PROCESSING_DEBOUNCE` | `0` seconds |
| `processing.timeout` | `CONVERSE_PROCESSING_TIMEOUT` | `60` seconds |
| `processing.lock_ttl` | `CONVERSE_PROCESSING_LOCK_TTL` | `90` seconds |
| `processing.lock_wait` | `CONVERSE_PROCESSING_LOCK_WAIT` | `60` seconds |
| `processing.dedupe_ttl` | `CONVERSE_PROCESSING_DEDUPE_TTL` | `86400` seconds |
| `processing.approval_ttl` | `CONVERSE_PROCESSING_APPROVAL_TTL` | `3600` seconds |
| `processing.max_attempts` | `CONVERSE_PROCESSING_MAX_ATTEMPTS` | `3` attempts |

The selected cache store must support atomic locks. Production applications with multiple queue workers or application nodes should use a shared cache store.

Inbound events carry their raw platform payload, but the transcript never stores it: `meta.raw` is stripped from every stored message.

Converse dispatches webhook work to the configured queue before returning the platform response. Use an asynchronous queue connection and run a queue worker in production; the `sync` queue processes handlers inside the webhook request and delays acknowledgement.

## Defining Bots

Bots are defined in your application's `routes/bot.php` file. Give each bot a name, an optional handler class, and one or more connection names:

```php
<?php

use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)
    ->connection('slack', 'telegram', 'whatsapp');
```

Each connection receives webhooks at `POST /converse/{bot}/{connection}`. The same URL accepts `GET` requests for platform verification handshakes. The example above accepts Slack events at `/converse/support/slack`, Telegram events at `/converse/support/telegram`, and WhatsApp events at `/converse/support/whatsapp`.

After defining a bot, configure the corresponding [Slack](#slack), [Telegram](#telegram), or [WhatsApp](#whatsapp) application to deliver events to its webhook URL.

Agent-driven bots are registered with `Converse::agent()` instead and are covered in [Integrating Laravel AI](#integrating-laravel-ai).

Every webhook URL must name its connection. Naming an unbound connection or unknown bot returns a `404` response.

A named bot may have one handler class. You may bind several bots to the same connection, but they will use the same platform credentials and identity.

## Writing Handlers

You may generate a handler class using the `make:bot` Artisan command:

```bash
php artisan make:bot SupportBot
```

The class is created in `app/Bots`. Implement a contract for each category of event the bot should handle:

```php
<?php

namespace App\Bots;

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\BotEvents\Message;

final class SupportBot implements HandlesActions, HandlesCommands, HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('How can I help?');
    }

    public function handleCommand(Command $command): void
    {
        match ($command->command) {
            'status' => $command->thread()->sendEphemeral('All systems operational.'),
            default => $command->thread()->sendEphemeral('Unknown command.'),
        };
    }

    public function handleAction(Action $action): void
    {
        match ($action->actionId) {
            'stop-support' => $action->thread()->unsubscribe(),
            default => $action->thread()->sendEphemeral('Unknown action.'),
        };
    }
}
```

The following handler contracts are available:

| Contract | Method | Event |
| --- | --- | --- |
| `HandlesDirectMessages` | `handleDirectMessage(Message $message)` | Direct messages |
| `HandlesSubscribedMessages` | `handleSubscribedMessage(Message $message)` | Messages in subscribed threads |
| `HandlesMentions` | `handleMention(Message $message)` | Messages that mention the bot |
| `HandlesMessages` | `handleMessage(Message $message)` | Otherwise unmatched messages |
| `HandlesMessageUpdates` | `handleMessageUpdate(MessageUpdated $event)` | Updated messages where supported |
| `HandlesMessageDeletions` | `handleMessageDeleted(MessageDeleted $event)` | Deleted messages where supported |
| `HandlesCommands` | `handleCommand(Command $command)` | Slash or application commands |
| `HandlesActions` | `handleAction(Action $action)` | Portable card button and select actions |
| `HandlesReactions` | `handleReaction(Reaction $reaction)` | Added or removed reactions |
| `HandlesEvents` | `handle(BotEvent $event)` | Events with no matching specialized handler |
| `HandlesFallback` | `handleFallback(BotEvent $event)` | Events with no matching handler |

Commands, actions, reactions, updates, and deletions are routed by category. Branch on `$command->command`, `$action->actionId`, or `$reaction->emoji` inside the corresponding method. Platform drivers remove a command's leading slash. If no specialized handler claims an event, `HandlesEvents` runs before the final `HandlesFallback` handler.

### Routing Messages

Converse routes a message to the first matching handler in the following order:

1. `HandlesDirectMessages` for direct conversations.
2. `HandlesSubscribedMessages` for subscribed threads.
3. `HandlesMentions` for mentions.
4. `HandlesMessages` for every other message.

Messages sent by the current bot are ignored. Messages from other bots remain available; use `User::$isBot` to identify any bot and `User::$isSelf` to identify the configured bot itself.

`HandlesMessages` is a catch-all contract. If a handler should only respond to specific text, branch inside the handler:

```php
public function handleMessage(Message $message): void
{
    match (strtolower(trim($message->text))) {
        '!help' => $message->thread()->send('Available commands: !help, !status'),
        '!status' => $message->thread()->send('All systems operational.'),
        default => null,
    };
}
```

## Events

Handlers receive normalized event objects containing a `ThreadId`, user, normalized fields, and platform metadata:

| Event | Properties |
| --- | --- |
| `Message` | `threadId`, `text`, `user`, `isMention`, `isDirectMessage`, `id`, `eventId`, `sentAt`, `editedAt`, `meta`, `skipped` |
| `MessageUpdated` | `message`, `previous`, `threadId`, `user`, `isDirectMessage`, `id` |
| `MessageDeleted` | `threadId`, `messageId`, `user`, `previous`, `deletedAt`, `id`, `raw`, `isDirectMessage` |
| `Action` | `threadId`, `actionId`, `user`, `value`, `messageId`, `id`, `raw` |
| `Reaction` | `threadId`, `emoji`, `user`, `messageId`, `added`, `id`, `raw` |
| `Command` | `threadId`, `command`, `user`, `text`, `id`, `raw` |

Every event provides `thread()` to access its active `Thread`. Its `user` property contains the platform identity.

Inbound message updates and deletions are currently normalized by the Slack driver. Telegram edits continue to arrive as ordinary `Message` events, and Telegram and WhatsApp do not provide general inbound message deletion events.

The event's `User` contains `id`, `name`, `username`, `isBot`, and `isSelf`.

`Message::$id` identifies a platform message. Redelivered messages are deduplicated against the stored transcript, so a message delivered as more than one event is only handled once, while an edit that changes the message is processed again. `Message::$eventId` identifies a webhook delivery when the platform supplies one and deduplicates updates, reactions, actions, and commands. The `sentAt` and `editedAt` properties are `DateTimeImmutable` instances when available, and `isEdited()` determines whether an edit timestamp is present.

A reaction's `ThreadId` identifies the conversation it belongs to, so replying through `$reaction->thread()` posts alongside the message that was reacted to. Slack uses the reacted message's timestamp, Telegram uses the forum topic containing it, and WhatsApp uses the customer conversation.

The `Reaction::$added` property is `true` when a reaction was added and `false` when it was removed. The `Reaction::is()` method compares known emoji across platform-specific formats:

```php
use Laravel\Converse\Enums\Emoji;

if ($reaction->is(Emoji::ThumbsUp)) {
    // Handle the reaction...
}
```

## Channels And Threads

Converse normalizes each platform into the same conversation hierarchy:

```text
Connection -> Channel -> Thread -> Message
```

- A connection is a named set of platform credentials, such as `slack-hr`. Multiple connections may use the same driver.
- A driver translates platform webhooks and API calls into Converse objects and operations, such as the `slack` driver.
- A `Channel` represents a platform destination, such as a Slack channel, Telegram chat, or WhatsApp customer conversation.
- A `Thread` represents the conversation context within that destination. Its platform thread identifier is optional.
- A `Message` represents one normalized incoming platform message within a thread. A message ID identifies the individual message, while its `ThreadId` identifies the conversation containing it.

The mapping depends on the platform:

| Platform | Channel | Thread | Message ID |
| --- | --- | --- | --- |
| Slack | Channel or direct-message channel ID | Root message timestamp; replies use the root message's `thread_ts` | Message timestamp |
| Telegram | Private chat, group, channel, or supergroup ID | Forum topic's `message_thread_id`, or `null` outside a topic | Chat ID and message ID |
| WhatsApp | Customer phone number | `null`; the customer conversation is the thread | WhatsApp message ID |

For example, two Slack reply threads in `C123` share one channel but have distinct transcripts and meta. Messages in two Telegram forum topics behave the same way. A Telegram chat without topics and a WhatsApp customer conversation instead use the channel root, represented by a `ThreadId` whose `thread` value is `null`.

Drivers perform this mapping in both directions. On receipt, the connection's driver converts a platform webhook into a normalized `Message`, `Action`, `Reaction`, `Command`, or other event carrying a `ThreadId`. On send, that same `ThreadId` selects the connection and gives its driver the platform destination:

```text
Platform webhook -> Driver -> Converse event -> Handler
Handler -> Thread::send() -> Driver -> Platform API
```

This lets one handler work across platforms without branching on their payload formats:

```php
public function handleMessage(Message $message): void
{
    $message->thread()->send("You said: {$message->text}");
}
```

The active thread is also the unit Converse uses for transcripts, subscriptions, meta, AI conversation pointers, and serialized processing. Work in separate threads may run independently, while handler work in the same thread does not run concurrently.

An event exposes its thread, and a thread exposes its parent channel:

```php
$thread = $message->thread();
$channel = $thread->channel();

$channel->send('A channel-level announcement.');

$anotherThread = $channel->thread('1700000000.000100');
$anotherThread->send('A reply in an existing thread.');
```

Messages sent through a `Channel` are posted at its root. Channel history spans every thread in the channel, while channel meta is isolated from the meta of each child thread.

Use `Channel::info()` to retrieve metadata when the driver supports it:

```php
$info = $channel->info();

$info?->id;
$info?->name;
$info?->isDirectMessage;
$info?->memberCount;
```

The `connection()` method returns the configured connection name, while `platform()` returns the underlying platform reported by the driver:

```php
$thread->connection(); // slack-hr
$thread->platform();   // slack
```

### Conversation Identifiers

`ChannelId` contains a connection and channel. `ThreadId` also contains an optional platform thread identifier:

```php
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;

$channelId = new ChannelId('slack', 'C123');
$threadId = new ThreadId('slack', 'C123', '1700000000.000100');
```

Both identifiers may be cast to strings and restored using `decode()`, making them suitable for application models or queued payloads:

```php
$encoded = (string) $threadId;
$threadId = ThreadId::decode($encoded);
```

`Message`, `User`, `ChannelId`, `ChannelInfo`, `ThreadId`, and `SentMessage` implement Laravel's `Arrayable` contract and PHP's `JsonSerializable` interface. Their array keys use snake case.

## Sending Messages

Use the active thread or channel to send a plain-text message:

```php
$message->thread()->send('Your request has been received.');
$message->thread()->channel()->send('A channel-level announcement.');
```

### Markdown

Wrap standard Markdown in a `Markdown` object when you want Converse to use each platform's Markdown renderer:

```php
use Laravel\Converse\ValueObjects\Markdown;

$thread->send(Markdown::make(
    "**Deployment complete**\n\nSee the [release notes](https://example.com/releases).",
));
```

### Cards

Portable cards describe semantic content once and let each driver choose its best native rendering. Card children retain their source order and may be grouped into sections:

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Text;

$thread->send(
    Card::make('Refund request')
        ->subtitle('Review required')
        ->children(
            Image::make('https://example.com/refunds/1042.png', 'Refund receipt'),
            Section::make(
                Text::make('**Order #1042** - $49.00'),
                Fields::make(
                    Field::make('Customer', 'Jane'),
                    Field::make('Plan', 'Pro'),
                ),
            ),
            Divider::make(),
            Actions::make(
                Button::make('approve-refund')->label('Approve')->value($order->id)->primary(),
                Button::make('deny-refund')->label('Deny')->danger(),
            ),
        )
        ->fallback('Refund request for order #1042'),
);
```

The portable element types are:

| Element | Purpose |
| --- | --- |
| `Text` | Markdown-formatted card content |
| `Image` | An absolute HTTP image URL with optional alt text |
| `Fields` and `Field` | A labeled group of values, with 1 to 25 fields |
| `Divider` | A semantic content separator |
| `Section` | An ordered, nested group of card elements |
| `Actions` | An action group containing 1 to 25 controls |
| `Button` | An action sent back to Converse |
| `LinkButton` | A button that opens a URL without requiring an action handler |
| `Select` | A compact single-choice menu |
| `RadioSelect` | A visible single-choice list |
| `CardLink` | An informational inline link among card content |
| `Table` | Structured headers and rows |

Action and select IDs must not be empty or contain `|`, since Telegram and WhatsApp use that character to encode the selected value. Selects require 1 to 100 options. Tables support 1 to 20 headers and up to 100 rows, and every row must match the header column count.

#### Selects

Both select types produce the same normalized `Action`: `actionId` contains the select ID and `value` contains the selected option value.

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Select;

$card = Card::make('Update order')->children(
    Actions::make(
        Select::make('priority')
            ->label('Priority')
            ->placeholder('Choose priority')
            ->option('High', 'high', 'Requires immediate attention')
            ->option('Medium', 'medium')
            ->option('Low', 'low'),
        RadioSelect::make('status')
            ->option('Open', 'open')
            ->option('In progress', 'in_progress')
            ->option('Done', 'done'),
    ),
);
```

Slack renders native static selects and radio buttons. Telegram renders each option as an inline callback button. WhatsApp renders a single select as a native list when the card fits list-message limits; mixed or unsupported action layouts fall back to numbered text.

#### Tables And Links

```php
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Table;

$card = Card::make('Invoices')->children(
    Table::make()
        ->headers(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->caption('Latest invoices')
        ->pageSize(10),
    CardLink::make('View all invoices', 'https://example.com/invoices'),
    Actions::make(
        LinkButton::make('Open billing', 'https://example.com/billing'),
    ),
);
```

Slack uses its native table block. Telegram uses a rich HTML table when available and a plain preformatted representation otherwise. WhatsApp uses a plain-text table. Inline links become platform-formatted links, while link buttons use native URL controls where available.

Portable means semantic equivalence, not identical presentation. Unsupported layouts are flattened without discarding their text or choices. Use a raw payload when an experience depends on a platform-specific layout system.

#### Action Callback Webhooks

An action button may deliver its normalized action directly to another HTTP endpoint:

```php
Button::make('approve')
    ->label('Approve')
    ->value($order->id)
    ->callbackUrl('https://example.com/webhooks/approval');
```

Converse stores the callback URL and original value in the configured cache for thirty days and sends only an opaque token through the chat platform. Use a persistent cache store such as `database` or Redis so buttons on older cards keep working across deploys. When the user clicks the button, Converse restores the original value, queues a `DeliverActionCallback` job, and continues routing the same action to the bot's local `HandlesActions` handler.

The callback receives JSON in this form:

```json
{
    "type": "action",
    "actionId": "approve",
    "value": "1042",
    "user": { "id": "U123", "name": "Alice" },
    "threadId": "slack:C123:T123",
    "messageId": "1700000000.000100",
    "deliveryId": "550e8400-e29b-41d4-a716-446655440000"
}
```

Each delivery includes `Converse-Delivery`, `Converse-Timestamp`, `Converse-Nonce`, and `Converse-Signature` headers. The signature is `v1=` followed by the hexadecimal HMAC-SHA256 of `{timestamp}.{nonce}.{raw request body}`, using the application key. Receivers should reject stale timestamps, record delivery IDs or nonces to prevent replay, and make processing idempotent because failed requests are retried. The default retry backoff is 10, 60, and 300 seconds.

A token is bound to the bot and channel it was rendered for, so it resolves for no one else. Buttons that must only be pressed once are marked with `once()`, which consumes the token the first time it resolves:

```php
Button::make('approve')
    ->label('Approve')
    ->value($order->id)
    ->callbackUrl('https://example.com/webhooks/approval')
    ->once();
```

Callback destinations must use HTTPS and resolve to a public IP address; requests are pinned to the validated address and never follow redirects. A button cannot combine `url()` and `callbackUrl()`.

When a platform needs a specialized payload, provide raw presentation data for that driver:

```php
$card = Card::make()
    ->fallback('Deployment complete.')
    ->raw('slack', ['blocks' => [/* ... */]]);
```

Converse continues to control transport fields such as channel, thread, recipient, and message identifiers.

### Editing, Deleting, And Reacting

Sending a message returns a `SentMessage`. Pass that object to mutation methods so Converse retains the destination and platform message ID:

```php
use Laravel\Converse\Enums\Emoji;

$sent = $thread->send('Working on it...');

$thread->react($sent, Emoji::Eyes);
$thread->edit($sent, 'All done!');
$thread->removeReaction($sent, Emoji::Eyes);
$thread->delete($sent);
```

The `edit`, `delete`, `react`, and `removeReaction` methods accept a `SentMessage`; they do not accept an inbound `Message` object. Unsupported editing, deletion, or reaction operations throw an `UnsupportedCapabilityException`, so guard them with the checks described under [Platform Capabilities](#platform-capabilities).

The `Emoji` enum translates common emoji into the format expected by each platform. Custom emoji strings are also accepted and are normalized by trimming whitespace, wrapping colons, and variation selectors.

### Ephemeral Messages

Within an event handler, `Thread::sendEphemeral()` addresses the event user:

```php
$command->thread()->sendEphemeral('Only you can see this response.');
```

Slack uses native ephemeral messages. Drivers without native ephemeral support attempt a direct message instead. Converse never falls back to a public message and throws when it cannot identify or reach the recipient.

A proactively resolved channel has no event user, so its recipient must be supplied explicitly:

```php
$channel->sendEphemeral('Only you can see this response.', 'U123');
```

### Mentions

Use `mention()` to render a platform-specific user mention from an `User` or platform user ID:

```php
$thread->send("Thanks {$thread->mention($message->user)}!");
```

### Sending Outside A Handler

Inject `BotRegistrar` into jobs, commands, or controllers and resolve the conversation from the bot that owns it:

```php
use Laravel\Converse\BotRegistrar;

final class SendDeploymentUpdates
{
    public function __construct(private BotRegistrar $converse) {}

    public function handle(): void
    {
        $bot = $this->converse->bot('support');

        $bot->channel('slack', 'C123')->send('The nightly deploy finished.');

        $bot->thread('slack', 'C123', '1700000000.000100')
            ->send('Replying in an existing thread.');

        $bot->sendDirectMessage('slack', 'U123')
            ->send('A private note.');
    }
}
```

These methods verify that the named bot is bound to the requested connection. If your application has stored an identifier and does not need bot-bound validation, resolve it directly:

```php
$channel = $this->converse->channelFor($channelId);
$thread = $this->converse->threadFor($threadId);
```

### Direct Messages

`sendDirectMessage()` opens or resolves a private conversation and returns its `Thread`. It does not send anything until a thread operation is called:

```php
use Laravel\Converse\ValueObjects\User;

$thread = $this->converse->sendDirectMessage('slack', 'U123456');
$thread->send('Your report is ready.');

$this->converse->sendDirectMessage('slack', new User('U123456'))
    ->send('This uses an user from an incoming event.');
```

Slack opens or resumes a conversation using its API. Telegram treats the user ID as a private chat ID and cannot initiate delivery until the user has started a conversation with the bot. WhatsApp treats the recipient ID as a phone number; free-form messages require an open 24-hour customer-service window.

### Platform Capabilities

Not every platform performs every operation. Threads and channels report what the active connection supports through the `Capability` enum, so a bot serving several platforms may branch instead of catching exceptions:

```php
use Laravel\Converse\Enums\Capability;

if ($thread->supports(Capability::DeleteMessage)) {
    $thread->delete($sent);
}

$channel->supports(Capability::GetChannel);
```

Cases are named for the agent tool performing the operation, so a tool and the capability it needs share a name. Each maps to a driver contract listed under [Custom Drivers](#custom-drivers), and the operation it guards throws an `UnsupportedCapabilityException` naming the connection and the capability when the platform cannot perform it.

## Thread Meta

Threads and channels may store arbitrary database-backed meta. Values must be JSON-serializable:

```php
$thread->putMeta('step', 'awaiting-order-number');

$thread->meta('step');
$thread->meta('missing', 'default');
$thread->meta();
$thread->forgetMeta('step');
```

Meta is scoped by bot, connection, channel, and thread. Channel meta uses the channel root and is isolated from child-thread meta. Threads created without a bot retain shared meta for direct package integrations. Stored meta persists until the thread is deleted.

Threads may also be subscribed. Messages in a subscribed thread are routed to `HandlesSubscribedMessages` until the subscription is removed:

```php
$thread->subscribe();
$thread->isSubscribed();
$thread->unsubscribe();
```

The `typing()` method requests the platform's typing indicator when supported. Operations that vary by platform are reported by the checks described under [Platform Capabilities](#platform-capabilities).

Agent bots expose platform profiles through their context tools: `GetUser` describes one user, defaulting to the sender driving the current turn, and `ListUsers` describes everyone seen in the thread in the same shape. Both complete available details through user lookup on supported connections.

## Message Concurrency

Converse handles one message at a time for each bot and thread. Locks are scoped to the bot and thread, so bots sharing a channel never affect each other.

Nothing a person sends is discarded. The newest message drives the turn, and the ones it superseded are handed to the handler through `$message->skipped`:

```php
public function handleDirectMessage(Message $message): void
{
    $messages = [...$message->skipped, $message];

    $message->thread()->send(
        collect($messages)->pluck('text')->implode("\n\n"),
    );
}
```

So a person firing off seven messages in a row gets one answer, to the seventh, with the first six on hand. A handler that ignores `$message->skipped` answers only the newest message, and the rest are still recorded as handled — read it, or say so in the reply. Agent bots fold them into the prompt for you.

A message arriving once the turn is running is drained into the next one rather than waiting for the person to send another.

Add a debounce window to group the rapid-fire messages people send on Telegram and WhatsApp into a single turn. On an idle thread, Converse waits before the first invocation and hands every message that landed inside the window to one handler call:

```php
Converse::bot('support', SupportBot::class)
    ->connection('whatsapp')
    ->debounce(2);
```

A turn also waits on its own for a burst that is still arriving: when a message lands after the turn was scheduled, the job returns to the queue for a second rather than opening on a partial batch, which hands the worker back so the rest of the burst can be recorded. It waits at most ten times in a row, so a thread nobody stops typing on is still answered. This needs no configuration; `debounce()` is for holding an idle thread open longer than that on purpose.

`debounce()` is expressed in whole seconds — the finest resolution Laravel's queue delays support — so the worker's own `--sleep` interval applies on top of the window. The window is fixed rather than sliding: it opens when the thread is idle and is not extended by later messages, and messages that arrive while a handler is running are drained immediately after it returns rather than waiting again.

Agent bots also steer. When a message arrives while a run is in flight, the active run is cancelled before anything is posted and a replacement run starts on the earlier and new messages together, so a correction like "actually, cancel that" lands before the agent acts on the request it was given.

### Everything Else

Actions, reactions, commands, and message edits are never collected into a turn. They wait for the thread's lock up to `processing.lock_wait`, then run under the same lock, so a button click never lands in the middle of a handler.

A handler that throws leaves its messages pending, and the queued job may retry them, so a transient failure is redelivered rather than lost. That redelivery is bounded by `processing.max_attempts`: once a thread's turn has failed that many times in a row, the batch it kept failing on is marked handled, the thread is told the message could not be handled, and the exception still reaches your queue's failed jobs. Without that bound a message the handler can never process would be replayed by every message that followed it. Each queued turn is bounded by `processing.timeout`. Agent turns that make several tool calls may need a larger value, and it should be raised together with `processing.lock_ttl`, which must stay above it so a thread's lock never expires while the turn is still running, and with the queue connection's `retry_after`, which must stay above both so the job is not retried while it is still running.

## Attachments

Files that arrive on a message are downloaded once, before any handler runs, and staged on a private disk. Handlers receive them on `$message->attachments` as `Attachment` value objects that already point at their staged copy, so nothing depends on a platform URL that may have expired:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;

public function handle(Message $message): void
{
    foreach ($message->attachments as $attachment) {
        $attachment->name;       // "quarter.pdf"
        $attachment->type;       // AttachmentType::Document
        $attachment->mimeType;   // "application/pdf", verified against the bytes
        $attachment->size;       // 20418

        if ($attachment->type === AttachmentType::Image) {
            $attachment->store("receipts/{$attachment->name}", 's3');
        }
    }
}
```

`contents()` returns the raw bytes and `store()` copies them onto any disk you choose. Both read from the staged copy: an `Attachment` never performs a network request of its own.

### Attachment Safety

Attachments are the one part of a bot where a stranger hands your application a file. The defaults are deliberately narrow, and you should widen them knowingly:

```php
'attachments' => [
    'disk' => env('CONVERSE_ATTACHMENTS_DISK'),
    'path' => env('CONVERSE_ATTACHMENTS_PATH', 'converse/attachments'),
    'max_bytes' => env('CONVERSE_ATTACHMENTS_MAX_BYTES', 10485760),
    'max_files' => env('CONVERSE_ATTACHMENTS_MAX_FILES', 5),
    'timeout' => env('CONVERSE_ATTACHMENTS_TIMEOUT', 30),

    'mime_types' => [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'application/pdf',
        'text/plain', 'text/csv',
    ],
],
```

`mime_types` is an allow-list rather than a block-list, and entries may use a subtype wildcard such as `image/*`. `image/svg+xml` and `text/html` are absent on purpose: both execute script in a browser, so allowing them turns a public disk into stored XSS on your own domain.

When `disk` is null your default filesystem disk is used. **Keep whichever disk you land on private.** These are files your users uploaded, so Converse writes them with private visibility and refuses to stage onto a disk it can tell the web reaches: one declared `'visibility' => 'public'`, or a local disk published through a `url`. Those attachments are dropped and reported rather than written somewhere a stranger could read them back.

Staging runs on the queue while handlers run later, so on more than one server the disk must be one every worker can read. That is the same disk your application already uses for uploads, which is why this follows `filesystems.default` rather than pinning `local`.

Every inbound file is checked twice. The media type the platform declares is matched against the allow-list before anything is downloaded, and the media type detected from the actual bytes is matched again before anything is written, so a `.png` that is really an HTML page is discarded. Size is enforced during the transfer rather than trusted from the platform's declaration: the download is aborted the moment it crosses the limit, so an endless or mis-declared body never reaches your disk. A file already staged for that message is re-checked against the current policy before it is reused. Downloads run only against each platform's own hosts over HTTPS, with redirects disabled, and each download is given whatever is left of the turn's time budget so one slow file cannot starve the handler that follows it.

An attachment that fails any check is dropped; the message it arrived with is still delivered. A single oversized video never costs the user the sentence they typed beside it.

Whether that drop is worth your attention depends on whose problem it is. A file the sender simply got wrong — an unsupported type, one too large, too many on one message — is not an error and is reported nowhere. A drop the sender could not have prevented — a download that failed or timed out, a disk Converse refuses to write to — reaches your exception handler, because it means the bot is broken rather than the file. Converse writes no log lines of its own for either.

A dropped file never reaches `$message->attachments`, so a handler only ever sees files it can actually read. It is not hidden, though: it moves to `$message->unavailable` carrying a short reason, and agents see it in the prompt as a tag they cannot fetch.

```
<attachment name="voice.ogg" type="audio" media_type="audio/ogg" unavailable="this bot cannot read audio files" />
```

Without that tag an agent sees a message whose file silently vanished, and the likeliest reply is that nothing arrived and the user should send it again — which fails the same way every time. The tag lets it say why instead.

### Sending Attachments

Threads send attachments on every platform, with an optional caption:

```php
use Laravel\Converse\ValueObjects\Attachment;

$thread->sendAttachment(Attachment::fromStorage('reports/quarter.pdf', 's3'), 'Latest numbers');
$thread->sendAttachment(Attachment::fromPath(storage_path('app/chart.png')));
$thread->sendAttachment(Attachment::fromContents($csv, 'export.csv', 'text/csv'));
$thread->sendAttachment(Attachment::fromUrl('https://example.com/logo.png'));
```

`fromUrl` hands the URL to Telegram and WhatsApp directly so neither your application nor Converse fetches it; Slack has no equivalent, so give it an attachment that carries bytes. Sending is guarded by `Capability::CreateAttachment`, and each one is recorded in the transcript alongside the message it accompanied.

## Message History

Converse records every inbound message and bot reply in its transcript tables, so channels and threads expose history on every platform:

```php
foreach ($thread->messages() as $message) {
    // Newest to oldest...
}

foreach ($thread->messages(20) as $message) {
    // The twenty newest...
}

foreach ($thread->messages(20, $oldestSeenMessageId) as $message) {
    // The twenty before that one...
}
```

History reads from the stored transcript, so Telegram and WhatsApp threads have durable history from the moment Converse starts receiving their messages. Channel iterators span every thread in the channel, while thread iterators stay within their thread.

Reads are always newest first and always bounded: a call with no limit stops at `SupportsListMessages::MAX_MESSAGES`, and a larger limit is clamped to it. Page further back by passing the id of the oldest message you have seen. Use `array_reverse` on a page you want to render in reading order.

When a thread has no stored transcript yet, drivers implementing `SupportsListMessages` fall back to a live platform fetch:

| Platform | Live History Fallback | Notes |
| --- | :-: | --- |
| Slack | ✅ | `conversations.history` and `conversations.replies` |
| Telegram | ❌ | No bot history API, so the driver does not implement `SupportsListMessages` |
| WhatsApp | ❌ | The Cloud API does not provide message history |

A thread with any stored messages reads only from the transcript; pre-installation Slack history is not merged into it.

`Thread::users()` returns the deduplicated human users found across the thread transcript, excluding bot users.

For queries beyond these iterators, the `Laravel\Converse\Models\Thread` and `Laravel\Converse\Models\Message` Eloquent models are the query surface. Applications may extend them and register replacements by assigning `ConverseManager::$threadModel` and `ConverseManager::$messageModel`.

All conversation persistence flows through the `Laravel\Converse\Contracts\ConversationStore` contract, bound to the database store by default. Applications may swap the implementation by rebinding the contract in a service provider:

```php
use App\Support\MongoConversationStore;
use Laravel\Converse\Contracts\ConversationStore;

$this->app->singleton(ConversationStore::class, MongoConversationStore::class);
```

### Pruning Transcripts

Nothing is ever pruned until you schedule Laravel's own `model:prune` command. Once you do, it drops every thread whose last message is older than `storage.retention` days:

```php
use Illuminate\Support\Facades\Schedule;
use Laravel\Converse\Models\Thread;

Schedule::command('model:prune', ['--model' => [Thread::class]])->daily();
```

A pruned thread takes its whole transcript with it, including its soft deleted messages, the files those messages staged, its meta, and its agent conversation pointer. Files kept outside the staging path are never touched, so an attachment your application sent from its own storage survives. Subscribed threads are never pruned, however old their last message is.

## Integrating Laravel AI

Everything described above works without AI. To let a Laravel AI agent answer on behalf of a bot, install the supported Laravel AI SDK version:

```bash
composer require laravel/ai
```

### Defining An Agent Bot

Agent-driven bots are registered with `Converse::agent()` in `routes/bot.php`. Classic `Converse::bot()` bots never run agents, and registering an agent through `Converse::bot()` throws:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');
```

By default the agent answers mentions, direct messages, and messages on subscribed threads with a fresh agent instance per turn. Everything else — plain channel messages, reactions, actions, and slash commands — is ignored. Mentions do not subscribe their thread unless you opt in:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->subscribeMentions();
```

While the agent works, Converse keeps the platform typing indicator alive — including the running tool's name on platforms that display status text — and posts the reply as one complete message when the run finishes.

A message that arrives on the thread while a run is in flight cancels it, and the run restarts on the earlier and newer messages combined.

### Overriding Agent Behavior

Attach a handler class with `withHandler()` to take over specific events manually. Handlers use the same contracts as classic bots and always take precedence over the agent — an event claimed by a handler never reaches the agent:

```php
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\BotEvents\Command;

class SupportCommands implements HandlesCommands
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send('Commands are handled manually.');
    }
}

Converse::agent('support', SupportAgent::class)
    ->withHandler(SupportCommands::class)
    ->connection('slack');
```

This is how reactions, actions, slash commands, message updates, and message deletions are supported on agent bots — implement their specialized handler contracts and respond manually. Implementing `HandlesMessages` claims every otherwise unmatched message, including messages that would otherwise reach the agent. `HandlesEvents` receives events with no specialized handler, and `HandlesFallback` remains the final fallback. An agent bot accepts one handler; attaching a second handler throws.

### Writing An Agent

Agents are ordinary Laravel AI agents:

```php
namespace App\Ai\Agents;

use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Facades\Converse;

final class SupportAgent implements Agent, HasTools, RemembersConversations
{
    use Promptable;
    use RemembersConversationsConcern;

    public function instructions(): string
    {
        return 'Help the customer resolve their support request.';
    }

    public function tools(): iterable
    {
        return [
            ...Converse::tools()->threadContext(),
            ...Converse::tools()->messaging()->without(DeleteMessage::class),
        ];
    }
}
```

Converse sends the message text as the prompt — combining a queued turn's messages into one — posts the completed reply back to the platform, and propagates failures so the queue job may be retried.

For agents implementing `RemembersConversations`, Converse starts and continues one Laravel AI conversation for each thread. The prompt is never seeded with replayed history. Instead, give the agent the thread context tools described below, so it reads the messages, users, profiles, and channel metadata it needs on demand, including the conversation that preceded the turn it was mentioned in.

After the first completed turn, Converse stores the Laravel AI conversation ID on the thread and uses `continue()` on every later turn. The Converse transcript and Laravel AI conversation remain separate stores linked only by `agent_conversation_id`; Laravel AI receives an opaque user when the conversation is created and no Converse model on continuation. Telegram forum topics are separate threads, ordinary Telegram groups share one conversation, and each WhatsApp sender has a separate conversation. Conversation mappings are scoped to the bot and thread and persist until the thread is deleted.

You may provide a closure when agent construction depends on the message or thread:

```php
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;

Converse::agent(
    'support',
    fn (Message $message, Thread $thread): Agent =>
        new SupportAgent(channel: $thread->threadId->channel),
)->connection('slack');
```

### Attachments And Agents

Staged attachments are passed to the agent as Laravel AI `Image`, `Video`, `Audio`, and `Document` files pointing at their disk, so they reach the model on the turn they arrived and are stored in Laravel AI's conversation history as a compact reference rather than an inlined copy. The prompt describes each file by name and media type only; the disk and path are never shown to the model.

The default `mime_types` allow-list covers images and documents, which every Laravel AI provider accepts. Audio and video are absent because most do not: Gemini takes them, while OpenAI and Anthropic reject an audio or video attachment outright. Add `audio/*` or `video/*` to the allow-list when your agent runs on a provider that can read them. Until you do, a voice note is [marked unavailable](#attachment-safety) rather than staged, and the agent is told it arrived and why it cannot read it.

> [!IMPORTANT]
> The contents of an attachment are untrusted input written by whoever sent it. A document can contain text addressed to your agent, and an agent with Converse tools can delete messages and manage subscriptions. Treat attachments the way you treat any user input reaching a tool: keep destructive tools behind [tool approvals](#writing-an-agent) on any bot that accepts files.

### Agent Tools

Converse provides fifteen tools under `Laravel\Converse\Ai\Tools`, each scoped to the active thread or its channel. Construct the ones an agent needs, or take a set from `Converse::tools()`:

```php
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Facades\Converse;

return [
    ...Converse::tools()->threadContext(),
    ...Converse::tools()->messaging()->without(DeleteMessage::class),
];
```

| Tool | Reads or writes | Platform |
| --- | --- | --- |
| `ListMessages` | Messages in the active thread or its channel, paged | Any |
| `ListUsers` | Platform profiles of the non-bot users seen in the active thread | Any |
| `GetUser` | Platform profile of one user, defaulting to the current sender | Any |
| `GetChannel` | Active channel metadata | Any |
| `GetAttachment` | One file staged from a message in the active thread | Any |
| `UpdateStatus` | Typing indicator and status | Any |
| `CreateMessage` | Posts an additional message | Any |
| `Slack\CreateEphemeralMessage` | Posts a message only the requester sees | Slack |
| `WhatsApp\CreateTemplateMessage` | Sends a pre-approved message template | WhatsApp |
| `CreateReaction` | Adds a reaction | Any |
| `DeleteReaction` | Removes a reaction | Any |
| `UpdateMessage` | Edits a message this bot posted | Any |
| `DeleteMessage` | Deletes a message this bot posted | Any |
| `CreateSubscription` | Subscribes to the active thread | Any |
| `DeleteSubscription` | Unsubscribes from the active thread | Any |

`Converse::tools()` returns a `Toolset`, a collection of every platform-agnostic tool. Narrow it to the set an agent needs:

| Set | Tools |
| --- | --- |
| `Converse::tools()` | Every set below |
| `Converse::tools()->threadContext()` | `ListMessages`, `ListUsers`, `GetUser`, `GetChannel`, `GetAttachment` |
| `Converse::tools()->messaging()` | `CreateMessage`, `UpdateMessage`, `DeleteMessage`, `CreateReaction`, `DeleteReaction`, `UpdateStatus` |
| `Converse::tools()->subscriptions()` | `CreateSubscription`, `DeleteSubscription` |

A toolset resolves its tools only while Converse is running the agent for a thread. Outside that scope — the same agent prompted directly, queued elsewhere, or exposed over another surface — it is empty, so the tools never register where they have no thread to act on.

Tools taken from a toolset run without approval. Drop the ones an agent should not hold with `without()`, and put the rest behind an approval with `requireApproval()`, which takes the tools to gate or gates the whole set when given none:

```php
return [
    ...Converse::tools()->threadContext(),
    ...Converse::tools()->messaging()->without(DeleteMessage::class),
    ...Converse::tools()->subscriptions()->requireApproval(),
];
```

A tool you construct yourself follows the Laravel AI default instead, so call `withoutApproval()` on a write tool that should run unattended, and `requireApproval()` on one that should not:

```php
return [
    ...Converse::tools()->threadContext(),
    new CreateMessage()->withoutApproval(),
    new DeleteMessage()->requireApproval(),
];
```

Every tool checks the active platform for the capability it needs and reports the limitation back to the agent instead of throwing, so one agent may serve several platforms. `Slack\CreateEphemeralMessage` and `WhatsApp\CreateTemplateMessage` are platform specific and stay out of every set, and an agent serving several platforms may hold both. Restrict `CreateTemplateMessage` to templates you have approved with WhatsApp:

```php
return [
    ...Converse::tools()->threadContext(),
    new CreateTemplateMessage(['order_update', 'appointment_reminder']),
];
```

`GetAttachment` reads one file that arrived earlier in the thread. Every `<attachment>` tag in a prompt or `ListMessages` result carries an `attachment_id`, and the agent passes that back to fetch the file. Text documents come back with their contents, up to 256 KB. Images, audio and video come back as details only, because a tool result is text and cannot carry bytes a model can look at — for those, the file has to arrive on the turn itself.

That distinction matters in practice. A file only reaches the model as something it can see when it arrives on a message that runs a turn, which means the agent must already be in the thread: mentioned, subscribed, or in a direct message. A file posted before the agent joined the thread is still downloaded, staged and recorded, and `GetAttachment` can read it if it is text, but its pixels were never in front of the model.

`ListMessages` reads the active thread by default and its top-level channel messages when the agent passes a `channel` scope. It returns the newest messages first, 50 at a time and at most 200, along with a `next_before_message_id` the agent passes back to read the page before it.

`GetUser` describes the sender when the agent omits `user_id`, and any other user it has seen when the agent passes one. Lookup by ID needs a connection supporting user lookup, such as Slack; elsewhere the tool reports that the platform performs no profile lookups rather than throwing. `ListUsers` returns the non-bot users observed in the thread transcript, which is who has spoken there rather than the full channel roster.

These tools cannot select another channel or thread. They read platform history where the connection supports it, such as Slack, and the stored transcript otherwise, so they work on every platform, including Telegram and WhatsApp.

When an approved tool is requested, Converse sends a portable approval card and stores a single-use continuation bound to the bot, thread, requester, and pending tool calls. Only the user who triggered the request may resume it. Approvals require an agent implementing `RemembersConversations` and durable Laravel AI conversation storage.

### Testing Agents

Laravel AI and Converse fakes may be used together:

```php
SupportAgent::fake(['Hello!']);
$converse = Converse::fake();

Converse::incoming('support', $message);

SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'hello'));
$converse->assertSent('Hello!');
```

## Configuring Platforms

### Slack

Create a Slack application at <https://api.slack.com/apps>. The following manifest provides a baseline for messages, mentions, reactions, direct messages, files, and channel metadata:

```yaml
display_information:
  name: Support Bot
features:
  bot_user:
    display_name: support
settings:
  event_subscriptions:
    request_url: https://example.com/converse/support/slack
    bot_events:
      - message.im
      - message.channels
      - reaction_added
      - reaction_removed
  interactivity:
    is_enabled: true
    request_url: https://example.com/converse/support/slack
oauth_config:
  scopes:
    bot:
      - channels:history
      - channels:read
      - chat:write
      - commands
      - files:read
      - files:write
      - im:history
      - im:read
      - im:write
      - reactions:read
      - reactions:write
```

Configure the application using `SLACK_BOT_TOKEN` and `SLACK_WEBHOOK_SECRET`, the signing secret shown under **Basic Information**. Add the corresponding Slack scopes and event subscriptions when using private channels, group direct messages, or other restricted conversation types.

Create each slash command in Slack and point its request URL to the same Converse webhook. Slack's assistant typing status may require additional Slack application access.

### Telegram

Create a bot using [@BotFather](https://t.me/BotFather), then configure `TELEGRAM_BOT_TOKEN` and `TELEGRAM_BOT_USERNAME`. Generate the webhook secret with `php artisan converse:webhook-secret telegram`.

Register the webhook and every update type understood by the Telegram driver:

```bash
curl "https://api.telegram.org/bot$TELEGRAM_BOT_TOKEN/setWebhook" \
    -d "url=https://example.com/converse/support/telegram" \
    -d "secret_token=$TELEGRAM_WEBHOOK_SECRET" \
    -d 'allowed_updates=["message","edited_message","channel_post","edited_channel_post","callback_query","message_reaction"]'
```

The `message_reaction` update must be requested explicitly because Telegram excludes it by default. Telegram privacy mode may prevent plain group messages from reaching a bot.

Telegram only delivers webhooks to ports `443`, `80`, `88`, and `8443` over a valid certificate. During local development, expose your application through a tunnel such as [Expose](https://expose.dev) or [ngrok](https://ngrok.com) and register the tunnel URL. Re-register the webhook whenever the tunnel URL changes, and remove it when you are done:

```bash
curl "https://api.telegram.org/bot$TELEGRAM_BOT_TOKEN/deleteWebhook"
```

### WhatsApp

Converse uses the [WhatsApp Business Cloud API](https://developers.facebook.com/docs/whatsapp/cloud-api). It receives messages over HTTPS webhooks.

#### Create a Meta App

1. Open [Meta for Developers](https://developers.facebook.com/apps), create a **Business** app, and add the **WhatsApp** product.
2. Open **WhatsApp > API Setup** and select or add the business phone number the bot will use.
3. Copy the **Phone Number ID** into `WHATSAPP_PHONE_NUMBER_ID`. This is the numeric ID shown by Meta, not the display phone number or WhatsApp Business Account ID.
4. Copy the temporary access token into `WHATSAPP_ACCESS_TOKEN` while developing.
5. Open **App Settings > Basic**, reveal the **App Secret**, and copy it into `WHATSAPP_APP_SECRET`.

The API Setup token expires and is only suitable for development. For production, create a System User in Meta Business Settings, grant it access to the WhatsApp app and account, and generate a permanent token with the required WhatsApp permissions.

#### Configure the Webhook

Add the WhatsApp credentials to the application environment and generate the webhook secret with `php artisan converse:webhook-secret whatsapp`:

```ini
WHATSAPP_ACCESS_TOKEN=...
WHATSAPP_APP_SECRET=...
WHATSAPP_WEBHOOK_SECRET=...
WHATSAPP_PHONE_NUMBER_ID=123456789012345
WHATSAPP_API_VERSION=v25.0
```

Then configure Meta:

1. Ensure the bot is registered in `routes/bot.php` with `->connection('whatsapp')`.
2. Open **WhatsApp > Configuration** in the Meta app dashboard.
3. Set the callback URL to the public Converse URL, such as `https://example.com/converse/support/whatsapp`.
4. Enter the exact value of `WHATSAPP_WEBHOOK_SECRET` in Meta's **Verify token** field.
5. Verify and save the callback URL.
6. Under **Webhook fields**, subscribe to `messages`.

Meta first sends a `GET` request containing `hub.verify_token` and `hub.challenge`. Converse compares the token against `WHATSAPP_WEBHOOK_SECRET` and returns the challenge. Event deliveries use `POST` and are accepted only when the `X-Hub-Signature-256` signature matches `WHATSAPP_APP_SECRET`.

The callback URL must be publicly reachable over HTTPS. During local development, expose the Laravel application with a secure tunnel and use its HTTPS URL in Meta. Point the tunnel at the same application serving the `/converse/{bot}/{connection}` route.

After verification, send a message from an allowed test recipient to the test number shown under **WhatsApp > API Setup**. Meta limits development numbers to recipients added on that page. Production phone numbers must complete Meta's registration and business requirements.

#### Messages

WhatsApp conversations are direct messages identified by the customer's phone number. The driver supports text, Markdown, locations, reactions, typing indicators, portable cards with up to three reply buttons, and portable selects rendered as list messages when possible.

Outgoing text longer than 4,096 characters is sent as multiple messages. Cards containing only three or fewer eligible actions use native reply buttons, whose labels may contain at most 20 characters. Cards containing one select and no other actions use a native list with up to 10 options. Cards that cannot fit WhatsApp's native limits fall back to formatted text, including numbered select choices.

#### Templates

Free-form messages, media, and interactive cards may only be sent within the rolling 24-hour customer-service window after the customer's latest message. Business-initiated messages outside that window require a pre-approved WhatsApp template; Converse does not silently substitute templates for regular messages. Use the thread capabilities to send an approved template or mark an inbound message as read:

```php
use Laravel\Converse\Facades\Converse;

$thread = Converse::sendDirectMessage('whatsapp', '15551234567');

$thread->sendTemplate('appointment_reminder', 'en', [[
    'type' => 'body',
    'parameters' => [
        ['type' => 'text', 'text' => 'Tomorrow at 2pm'],
    ],
]]);

$thread->markAsRead('wamid.inbound-message-id');
```

Create and approve templates in [WhatsApp Manager](https://business.facebook.com/wa/manage/message-templates/) before sending them. The template name, language, component order, and parameter types must match the approved template.

## Exceptions

Every exception Converse throws extends `Laravel\Converse\Exceptions\ConverseException`, so a single catch covers the package:

| Exception | Thrown when |
| --- | --- |
| `InvalidBotException` | A bot is defined or used incorrectly: two handlers for one slot, an agent registered through `bot()`, a bot with no connection, or a connection the bot is not bound to. |
| `BotNotRegisteredException` | An event or thread names a bot that was never registered. |
| `InvalidConnectionException` | A connection is missing from `config('converse.connections')`, or a default connection was requested. |
| `UnsupportedCapabilityException` | The connection cannot perform the operation, as described under [Platform Capabilities](#platform-capabilities). |
| `InvalidCardException` | A portable card is invalid, or exceeds a platform limit while rendering. |
| `InvalidIdentifierException` | A thread or channel identifier cannot be decoded. |
| `AttachmentException` | An attachment cannot be downloaded, read, or staged safely. `AttachmentTooLargeException` extends it. |
| `DriverException` | A platform API answered with an error or an unusable response. `DriverRequestException` extends it and carries the rejected response with the credentials scrubbed from its message. |
| `AgentException` | An agent bot cannot resolve an agent, or an agent tool ran outside a Converse event. |
| `InvalidActionCallbackException` | An action callback URL is not HTTPS or does not resolve to a public address. |
| `UnsupportedCacheStoreException` | The configured cache store does not support the locks message concurrency needs. |

## Testing

`Converse::fake()` replaces configured platform drivers with an in-memory fake. You may dispatch normalized events using `Converse::incoming()` and assert against outgoing behavior:

```php
use Laravel\Converse\ValueObjects\User;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\ValueObjects\ThreadId;

final class TestBot implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send("Hello, {$message->text}!");
    }
}

$fake = Converse::fake();

Converse::bot('support', TestBot::class)
    ->connection('slack');

Converse::incoming('support', new Message(
    threadId: new ThreadId('slack', 'C123'),
    text: 'Taylor',
    user: new User('U1'),
    sentAt: new DateTimeImmutable,
    isDirectMessage: true,
));

$fake->assertSent('Hello, Taylor!');
```

The fake also provides `assertDirectMessageSent()`, `assertTemplateSent()`, and `assertMarkedAsRead()`:

```php
Converse::bot('support')->sendDirectMessage('slack', 'U1')
    ->send('Your report is ready.');

$fake->assertDirectMessageSent('slack', 'U1', 'Your report is ready.');

$thread = Converse::threadFor(new ThreadId('whatsapp', '15551234567'));
$thread->sendTemplate('appointment_reminder', 'en');
$thread->markAsRead('wamid.inbound-message-id');

$fake->assertTemplateSent('appointment_reminder', 'en');
$fake->assertMarkedAsRead('wamid.inbound-message-id');
```

String assertions perform substring matching. Closures may inspect the sent content and `ThreadId` for more specific assertions.

## Custom Drivers

Custom drivers should extend `Laravel\Converse\Drivers\Driver` and implement `verify`, `events`, and `send`. Message editing is available by implementing `SupportsUpdateMessages`. The base driver provides the configured connection and platform names and plain user-ID mentions. Once your concrete driver is implemented, register it using the `extend` method:

```php
use App\Converse\MatrixDriver;
use Laravel\Converse\Facades\Converse;

Converse::extend('matrix', fn ($app, array $config) => new MatrixDriver($config));
```

Add a `matrix` connection to `converse.connections` and bind bots to it using `->connection('matrix')`.

Optional platform capabilities are represented by contracts in `Laravel\Converse\Contracts\Drivers`. Each has a matching `Laravel\Converse\Enums\Capability` case, so implementing the contract is all a custom driver needs for `supports()` to report it:

| Contract | `Capability` | Slack | Telegram | WhatsApp | Behavior When Unsupported |
| --- | --- | :-: | :-: | :-: | --- |
| `SupportsGetAttachments` | `GetAttachment` | ✅ | ✅ | ✅ | Inbound attachments are discarded |
| `SupportsGetChannels` | `GetChannel` | ✅ | ✅ | ❌ | Returns `null` |
| `SupportsCreateDirectMessages` | `CreateDirectMessage` | ✅ | ✅ | ✅ | Throws |
| `SupportsCreateEphemeralMessages` | `CreateEphemeralMessage` | ✅ | ❌ | ❌ | Attempts a direct-message fallback |
| `SupportsCreateAttachments` | `CreateAttachment` | ✅ | ✅ | ✅ | Throws |
| `SupportsListMessages` | `ListMessages` | ✅ | ❌ | ❌ | Falls back to the stored transcript |
| `SupportsCreateInlineResponses` | `CreateInlineResponse` | ✅ | ❌ | ✅ | Returns `204 No Content` |
| `SupportsDeleteMessages` | `DeleteMessage` | ✅ | ✅ | ❌ | Throws |
| `SupportsUpdateMessages` | `UpdateMessage` | ✅ | ✅ | ❌ | Throws |
| `SupportsCreateReactions, SupportsDeleteReactions` | `CreateReaction`, `DeleteReaction` | ✅ | ✅ | ✅ | Throws |
| `SupportsCreateReadReceipts` | `CreateReadReceipt` | ❌ | ❌ | ✅ | Throws |
| `SupportsCreateTemplateMessages` | `CreateTemplateMessage` | ❌ | ❌ | ✅ | Throws |
| `SupportsUpdateStatuses` | `UpdateStatus` | ✅ | ✅ | ✅ | Does nothing |
| `SupportsGetUsers` | `GetUser` | ✅ | ❌ | ❌ | Returns `null` |

Override `mention()` when the platform has special mention syntax.

## Contributing

Thank you for considering contributing to Converse! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code Of Conduct

To ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/converse/security/policy) for information about reporting security vulnerabilities.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
