<p align="center"><img src="/art/logo.svg" alt="Laravel Converse Logo"></p>

<p align="center">
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/dt/laravel/converse" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/v/laravel/converse" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/l/laravel/converse" alt="License"></a>
</p>

## Introduction

Laravel Converse provides an expressive, Laravel-native API for building bots on Slack, Telegram, and WhatsApp. It normalizes supported platform webhooks into message, action, reaction, and command objects, while outgoing messages may use plain text, Markdown, attachments, streams, or portable cards.

Bots respond through handler classes, while agent-driven bots answer through an optional [Laravel AI SDK](https://github.com/laravel/ai) agent. Converse verifies incoming webhooks, dispatches their processing to your queue, serializes work within each thread, and persists every conversation in your database: threads, the full message transcript in both directions, subscriptions, and thread state all survive cache flushes and restarts. The cache handles coordination and expiring values such as locks, deduplication markers, action callbacks, and approvals.

## Installation

Converse requires PHP 8.4 and Laravel 13. You may install it using Composer:

```bash
composer require laravel/converse
```

The service provider is discovered automatically and the package's migrations load automatically, so running your migrations creates the Converse tables:

```bash
php artisan migrate
```

Publish the configuration and bot registration files using the following commands:

```bash
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-bots
```

These commands create `config/converse.php` and `routes/bot.php` in your application. To customize the schema, publish the migrations with the `converse-migrations` tag and set `ConverseManager::$runsMigrations = false` in a service provider so the package stops loading its own copies.

## Configuration

Converse includes named connections for Slack, Telegram, and WhatsApp. Add the credentials for the platforms your application uses to its environment file:

```ini
SLACK_BOT_TOKEN=xoxb-...
SLACK_SIGNING_SECRET=...

TELEGRAM_BOT_TOKEN=...
TELEGRAM_BOT_USERNAME=...
TELEGRAM_WEBHOOK_SECRET_TOKEN=...

WHATSAPP_ACCESS_TOKEN=...
WHATSAPP_APP_SECRET=...
WHATSAPP_VERIFY_TOKEN=...
WHATSAPP_PHONE_NUMBER_ID=...
WHATSAPP_API_VERSION=v25.0
```

Each entry in `converse.connections` is a named connection. You may define multiple connections using the same driver when a bot serves more than one workspace or account:

```php
'connections' => [
    'slack' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_BOT_TOKEN'),
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
    ],

    'slack-hr' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_HR_BOT_TOKEN'),
        'signing_secret' => env('SLACK_HR_SIGNING_SECRET'),
    ],
],
```

Converse does not have a default connection. Bots and outbound operations always identify a connection by name.

The remaining configuration options control package infrastructure and processing behavior:

| Configuration | Environment Variable | Default |
| --- | --- | --- |
| `storage.driver` | `CONVERSE_STORAGE_DRIVER` | `database` |
| `storage.connection` | `CONVERSE_STORAGE_CONNECTION` | Application database connection |
| `storage.retention_days` | `CONVERSE_STORAGE_RETENTION_DAYS` | `0` (keep forever) |
| `cache.store` | `CONVERSE_CACHE_STORE` | Application cache store |
| `queue.connection` | `CONVERSE_QUEUE_CONNECTION` | Application queue connection |
| `queue.queue` | `CONVERSE_QUEUE` | Application queue |
| `callbacks.signing_secret` | `CONVERSE_CALLBACK_SECRET` | `APP_KEY` |
| `callbacks.ttl` | `CONVERSE_CALLBACK_TTL` | `2592000` seconds |
| `callbacks.timeout` | `CONVERSE_CALLBACK_TIMEOUT` | `10` seconds |
| `callbacks.tries` | `CONVERSE_CALLBACK_TRIES` | `3` attempts |
| `callbacks.allow_http` | `CONVERSE_CALLBACK_ALLOW_HTTP` | Enabled in `local` and `testing` environments |
| `callbacks.allow_private_networks` | `CONVERSE_CALLBACK_ALLOW_PRIVATE_NETWORKS` | Enabled in `local` and `testing` environments |
| `callbacks.queue.connection` | `CONVERSE_CALLBACK_QUEUE_CONNECTION` | `CONVERSE_QUEUE_CONNECTION` |
| `callbacks.queue.queue` | `CONVERSE_CALLBACK_QUEUE` | `CONVERSE_QUEUE` |
| `streaming.interval` | `CONVERSE_STREAM_INTERVAL` | `1000` milliseconds |
| `attachments.disk` | `CONVERSE_ATTACHMENT_DISK` | `null` (attachments stay on the platform) |
| `attachments.directory` | `CONVERSE_ATTACHMENT_DIRECTORY` | `converse` |
| `attachments.max_size` | `CONVERSE_ATTACHMENT_MAX_SIZE` | `20971520` bytes |
| `attachments.timeout` | `CONVERSE_ATTACHMENT_TIMEOUT` | `30` seconds |
| `processing.concurrency.debounce` | `CONVERSE_DEBOUNCE` | `1500` milliseconds |
| `processing.concurrency.lock_seconds` | `CONVERSE_LOCK_SECONDS` | `90` seconds |
| `processing.concurrency.wait_seconds` | `CONVERSE_LOCK_WAIT_SECONDS` | `60` seconds |
| `processing.approval_ttl` | `CONVERSE_APPROVAL_TTL` | `3600` seconds |

The selected cache store must support atomic locks. Production applications with multiple queue workers or application nodes should use a shared cache store.

Every message is stored with its raw platform payload. To bound transcript growth, set `storage.retention_days` to a number of days and schedule Laravel's `model:prune` command over the Converse models:

```php
use Laravel\Converse\Models\Message;
use Laravel\Converse\Models\Thread;

Schedule::command('model:prune', ['--model' => [Thread::class, Message::class]])->daily();
```

Pruning removes threads and messages older than the retention period. A retention of `0` keeps the transcript forever.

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

use Laravel\Converse\Action;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Message;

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

Messages authored by the current bot are ignored. Messages from other bots remain available; use `Author::$isBot` to identify any bot and `Author::$isCurrentBot` to identify the configured bot itself.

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

Handlers receive normalized event objects containing a `ThreadId`, author, normalized fields, and the untouched platform payload in `raw`:

| Event | Properties |
| --- | --- |
| `Message` | `threadId`, `text`, `author`, `isMention`, `isDirectMessage`, `id`, `eventId`, `sentAt`, `editedAt`, `raw`, `attachments`, `skipped` |
| `MessageUpdated` | `message`, `previous`, `threadId`, `author`, `isDirectMessage`, `id` |
| `MessageDeleted` | `threadId`, `messageId`, `author`, `previous`, `deletedAt`, `id`, `raw`, `isDirectMessage` |
| `Action` | `threadId`, `actionId`, `author`, `value`, `messageId`, `id`, `raw` |
| `Reaction` | `threadId`, `emoji`, `author`, `messageId`, `added`, `id`, `raw` |
| `Command` | `threadId`, `command`, `author`, `text`, `id`, `raw` |

Every event provides `thread()` to access its active `Thread` and `user()` to access the application user resolved for its author.

Inbound message updates and deletions are currently normalized by the Slack driver. Telegram edits continue to arrive as ordinary `Message` events, and Telegram and WhatsApp do not provide general inbound message deletion events.

The event's `Author` contains `id`, `name`, `username`, `email`, `isBot`, `isCurrentBot`, and any platform-specific data supplied by the driver in `raw`.

`Message::$id` identifies a platform message and is used for deduplication, so a message delivered as more than one event is only handled once. `Message::$eventId` identifies a webhook delivery when the platform supplies one, and deduplicates edits, which repeat the id of the message they edit. The `sentAt` and `editedAt` properties are `DateTimeImmutable` instances when available, and `isEdited()` determines whether an edit timestamp is present.

The `Reaction::$added` property is `true` when a reaction was added and `false` when it was removed. The `Reaction::is()` method compares known emoji across platform-specific formats:

```php
use Laravel\Converse\Emoji;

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

For example, two Slack reply threads in `C123` share one channel but have distinct transcripts and state. Messages in two Telegram forum topics behave the same way. A Telegram chat without topics and a WhatsApp customer conversation instead use the channel root, represented by a `ThreadId` whose `thread` value is `null`.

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

The active thread is also the unit Converse uses for transcripts, subscriptions, state, AI conversation pointers, debouncing, and serialized processing. Work in separate threads may run independently, while handler work in the same thread does not run concurrently.

An event exposes its thread, and a thread exposes its parent channel:

```php
$thread = $message->thread();
$channel = $thread->channel();

$channel->send('A channel-level announcement.');

$anotherThread = $channel->thread('1700000000.000100');
$anotherThread->send('A reply in an existing thread.');
```

Messages sent through a `Channel` are posted at its root. Channel history spans every thread in the channel, while channel state is isolated from the state of each child thread.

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
use Laravel\Converse\ChannelId;
use Laravel\Converse\ThreadId;

$channelId = new ChannelId('slack', 'C123');
$threadId = new ThreadId('slack', 'C123', '1700000000.000100');
```

Both identifiers may be cast to strings and restored using `decode()`, making them suitable for application models or queued payloads:

```php
$encoded = (string) $threadId;
$threadId = ThreadId::decode($encoded);
```

`Message`, `Author`, `Attachment`, `ChannelId`, `ChannelInfo`, `ThreadId`, and `SentMessage` implement Laravel's `Arrayable` contract and PHP's `JsonSerializable` interface. Their array keys use snake case.

## Sending Messages

Use the active thread or channel to send a plain-text message:

```php
$message->thread()->send('Your request has been received.');
$message->thread()->channel()->send('A channel-level announcement.');
```

### Markdown

Wrap standard Markdown in a `Markdown` object when you want Converse to use each platform's Markdown renderer:

```php
use Laravel\Converse\Markdown;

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
        ->align(['left', 'center', 'right'])
        ->caption('Latest invoices')
        ->pageSize(10),
    CardLink::make('View all invoices', 'https://example.com/invoices'),
    Actions::make(
        LinkButton::make('Open billing')->url('https://example.com/billing'),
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

Converse stores the callback URL and original value in the configured cache and sends only an opaque token through the chat platform. Use a persistent cache store such as `database` or Redis so buttons on older cards keep working across deploys. When the user clicks the button, Converse restores the original value, queues a `DeliverActionCallback` job, and continues routing the same action to the bot's local `HandlesActions` handler.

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

Each delivery includes `Converse-Delivery`, `Converse-Timestamp`, `Converse-Nonce`, and `Converse-Signature` headers. The signature is `v1=` followed by the hexadecimal HMAC-SHA256 of `{timestamp}.{nonce}.{raw request body}`, using `callbacks.signing_secret`. Receivers should reject stale timestamps, record delivery IDs or nonces to prevent replay, and make processing idempotent because failed requests are retried. The default retry backoff is 10, 60, and 300 seconds.

Production defaults require HTTPS and reject destinations resolving to private or reserved IP addresses. Local and testing environments permit HTTP and private networks by default. Override `CONVERSE_CALLBACK_ALLOW_HTTP` or `CONVERSE_CALLBACK_ALLOW_PRIVATE_NETWORKS` only when the destination is trusted. A button cannot combine `url()` and `callbackUrl()`.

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
use Laravel\Converse\Emoji;

$sent = $thread->send('Working on it...');

$thread->react($sent, Emoji::Eyes);
$thread->edit($sent, 'All done!');
$thread->removeReaction($sent, Emoji::Eyes);
$thread->delete($sent);
```

The `edit`, `delete`, `react`, and `removeReaction` methods accept a `SentMessage`; they do not accept an inbound `Message` object. Unsupported deletion or reaction operations throw a `RuntimeException`.

The `Emoji` enum translates common emoji into the format expected by each platform. Custom emoji strings are also accepted and are normalized by trimming whitespace, wrapping colons, and variation selectors.

### Ephemeral Messages

Within an event handler, `Thread::sendEphemeral()` addresses the event author:

```php
$command->thread()->sendEphemeral('Only you can see this response.');
```

Slack uses native ephemeral messages. Drivers without native ephemeral support attempt a direct message instead. Converse never falls back to a public message and throws when it cannot identify or reach the recipient.

A proactively resolved channel has no event author, so its recipient must be supplied explicitly:

```php
$channel->sendEphemeral('Only you can see this response.', 'U123');
```

### Mentions

Use `mention()` to render a platform-specific user mention from an `Author` or platform user ID:

```php
$thread->send("Thanks {$thread->mention($message->author)}!");
```

### Attachments

Incoming files are exposed as `Attachment` objects. Their contents are downloaded lazily:

```php
foreach ($message->attachments as $attachment) {
    $attachment->type;
    $attachment->name;
    $attachment->mimeType;
    $attachment->size;
    $attachment->width;
    $attachment->height;

    $contents = $attachment->contents();
    $path = $attachment->store(directory: 'converse', disk: 'local');
}
```

Remote downloads are streamed and bounded by `converse.attachments.max_size` and `converse.attachments.timeout`.

Pass outgoing attachments as the second argument to `send()`:

```php
use Laravel\Converse\Attachment;

$thread->send('Here is the report.', [
    Attachment::fromStorage('reports/annual.pdf'),
    Attachment::fromStorage('reports/annual.pdf', disk: 's3'),
    Attachment::fromPath(storage_path('report.pdf')),
    Attachment::fromContent($pdf, 'report.pdf', 'application/pdf'),
    Attachment::fromUrl('https://example.com/report.pdf'),
]);
```

The attachment type is inferred from its filename or MIME type. Override it when necessary:

```php
use Laravel\Converse\AttachmentType;

Attachment::fromStorage('voice.bin')->as(AttachmentType::Audio);
Attachment::fromStorage('clip.bin')->as(AttachmentType::Video);
Attachment::fromStorage('diagram.bin')->as(AttachmentType::Image);
```

Drivers opt into attachments by implementing `SupportsAttachments`. Sending attachments through an unsupported driver throws a `RuntimeException`. A platform may deliver the text and attachments as separate platform messages even though they are supplied in one `send()` call.

#### Storing Attachments

The transcript records attachment metadata and a pointer to wherever the bytes already live. For an inbound file that pointer is the platform itself, so `contents()` re-downloads from Slack, Telegram, or WhatsApp every time. That keeps writes cheap, but the file outlives your transcript only as long as the platform keeps it and the connection's credentials stay valid.

Name a disk in `attachments.disk` when your bots should own their files instead:

```php
'attachments' => [
    'disk' => env('CONVERSE_ATTACHMENT_DISK', 's3'),
],
```

Every attachment those bots receive or send is then written to that [filesystem disk](https://laravel.com/docs/filesystem) before its transcript row is saved, and the row points at the disk instead of the platform. Files land in `converse.attachments.directory` under a random name that keeps the original extension.

A handler may declare its own disk with the `StoresAttachments` attribute:

```php
use Laravel\Converse\Attributes\StoresAttachments;

#[StoresAttachments(disk: 's3')]
final class SupportBot
{
    // ...
}
```

Registration takes precedence over both:

```php
Converse::bot('support', SupportHandler::class)
    ->connection('slack')
    ->storeAttachments('s3');
```

Omitting the disk everywhere but still enabling storage uses your application's default disk. Handlers on the same bot that declare different disks throw a `LogicException`, as conflicting `Debounce` attributes do.

Reading an attachment back is unchanged: the source is an implementation detail of the pointer, so `contents()` and `store()` behave the same whichever kind of pointer the row holds.

```php
foreach ($thread->messages() as $message) {
    foreach ($message->attachments as $attachment) {
        $contents = $attachment->contents();
    }
}
```

Storing is best-effort. A download or disk write that fails is reported through your exception handler and the attachment keeps its platform pointer, so one unreachable file never fails the turn or blocks the rest of the message.

Attachments already sourced from a disk, such as those built with `Attachment::fromStorage()`, are recorded as they are rather than copied.

Two consequences worth planning for. Storing resolves the bytes during the queued job rather than lazily, so a bot receiving large files pays that download on every message. And pruning the transcript with `converse.storage.retention_days` deletes rows, not files; sweep the disk yourself if stored attachments should not outlive their messages.

### Streaming

The `stream()` method accepts a string, an iterable of text deltas, or a Laravel AI streamed response:

```php
$thread->stream((function () {
    yield 'Preparing';
    yield ' your report';
    yield '...';
})());
```

Slack uses its native streaming API when available and falls back to message edits if native streaming cannot start. Telegram sends a placeholder and edits it at the interval configured by `converse.streaming.interval`. The edit-based fallback repairs incomplete Markdown while the stream is in progress. WhatsApp buffers the complete stream and sends it as one or more messages because the Cloud API cannot edit messages.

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
use Laravel\Converse\Author;

$thread = $this->converse->sendDirectMessage('slack', 'U123456');
$thread->send('Your report is ready.');

$this->converse->sendDirectMessage('slack', new Author('U123456'))
    ->send('This uses an author from an incoming event.');
```

Slack opens or resumes a conversation using its API. Telegram treats the user ID as a private chat ID and cannot initiate delivery until the user has started a conversation with the bot. WhatsApp treats the recipient ID as a phone number; free-form messages require an open 24-hour customer-service window.

## Thread State

Threads and channels may store arbitrary database-backed state. Values must be JSON-serializable:

```php
$thread->putState('step', 'awaiting-order-number');

$thread->state('step');
$thread->state('missing', 'default');
$thread->state();
$thread->forgetState('step');
```

State is scoped by bot, connection, channel, and thread. Channel state uses the channel root and is isolated from child-thread state. Threads created without a bot retain shared state for direct package integrations. Stored state persists until the thread is pruned.

Threads may also be subscribed. Messages in a subscribed thread are routed to `HandlesSubscribedMessages` until the subscription is removed:

```php
$thread->subscribe();
$thread->isSubscribed();
$thread->unsubscribe();
```

The `typing()` method requests the platform's typing indicator when supported. `supportsReactions()` reports whether the current driver supports reaction mutations.

## Resolving Users

Define how platform authors map to your application's authenticated users in a service provider:

```php
use App\Models\User;
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;

Converse::resolveUsersUsing(function (Author $author, string $connection): ?User {
    return match ($connection) {
        'slack' => User::where('slack_user_id', $author->id)->first(),
        'telegram' => User::where('telegram_user_id', $author->id)->first(),
        default => null,
    };
});
```

Events and their active thread then expose the identified user, or `null` when the author cannot be mapped:

```php
$user = $message->user();
$user = $message->thread()->user();
```

## Message Concurrency

Incoming messages are grouped by bot and thread during the configured debounce window. Converse invokes the handler with the latest message and exposes earlier messages through `$message->skipped`:

```php
public function handleDirectMessage(Message $message): void
{
    $messages = [...$message->skipped, $message];

    $message->thread()->send(
        collect($messages)->pluck('text')->implode("\n\n"),
    );
}
```

Messages that arrive while a handler is running are drained after it completes. On agent bots, a message that arrives while the agent is running instead cancels the run and starts a replacement with the combined messages. Handler and agent execution is serialized with a cache lock for the thread. Actions, reactions, and commands are processed individually under the same lock.

Override the application debounce for a handler using the `Debounce` attribute:

```php
use Laravel\Converse\Attributes\Debounce;

#[Debounce(0)]
final class SupportBot
{
    // ...
}
```

A value of `0` removes the queue delay, although messages accumulated before processing begins may still be grouped. An explicit `->debounce(500)` call on the bot definition takes precedence over the handler attribute.

Handler attributes follow the same precedence throughout the package: configuration provides the default, a handler attribute overrides it, and a call on the bot definition wins. `SubscribesToMentions` and `StoresAttachments` work the same way as `Debounce`.

## Message History

Converse records every inbound message and bot reply in its transcript tables, so channels and threads expose history on every platform:

```php
foreach ($thread->messages() as $message) {
    // Newest to oldest...
}

foreach ($thread->allMessages() as $message) {
    // Oldest to newest...
}
```

History reads from the stored transcript, so Telegram and WhatsApp threads have durable history from the moment Converse starts receiving their messages. Channel iterators span every thread in the channel, while thread iterators stay within their thread.

When a thread has no stored transcript yet, drivers implementing `SupportsHistory` fall back to a live platform fetch:

| Platform | Live History Fallback | Notes |
| --- | :-: | --- |
| Slack | ✅ | `conversations.history` and `conversations.replies` |
| Telegram | ❌ | No bot history API, so the driver does not implement `SupportsHistory` |
| WhatsApp | ❌ | The Cloud API does not provide message history |

A thread with any stored messages reads only from the transcript; pre-installation Slack history is not merged into it.

`Thread::participants()` returns the deduplicated human authors found across the thread transcript, excluding bot authors.

For queries beyond these iterators, the `Laravel\Converse\Models\Thread` and `Laravel\Converse\Models\Message` Eloquent models are the query surface. Applications may extend them and register replacements by assigning `ConverseManager::$threadModel` and `ConverseManager::$messageModel`.

All conversation persistence flows through the `Laravel\Converse\Contracts\ConversationStore` contract, resolved through a storage manager whose driver is selected by `storage.driver` (`CONVERSE_STORAGE_DRIVER`, `database` by default). Applications may register their own driver in a service provider and select it from configuration:

```php
use App\Support\MongoConversationStore;
use Laravel\Converse\Storage\ConversationStoreManager;

$this->app->make(ConversationStoreManager::class)->extend('mongo', fn ($app) => new MongoConversationStore(...));
```

Rebinding the `ConversationStore` contract directly in the container also works.

Custom stores receive outbound attachments as the final argument of `storeAssistantMessage()`, and are free to persist them however they like:

```php
public function storeAssistantMessage(?string $bot, SentMessage $sent, string $text, ?array $meta = null, array $attachments = []): void
```

## Integrating Laravel AI

Everything described above works without AI. To let a Laravel AI agent answer on behalf of a bot, install the supported Laravel AI SDK version:

```bash
composer require "laravel/ai:^0.10.3"
```

### Defining An Agent Bot

Agent-driven bots are registered with `Converse::agent()` in `routes/bot.php`. Classic `Converse::bot()` bots never run agents, and registering an agent through `Converse::bot()` throws:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');
```

By default the agent answers mentions, direct messages, and messages on subscribed threads with a fresh agent instance per turn. Everything else — plain channel messages, reactions, actions, and slash commands — is dropped. Mentions do not subscribe their thread unless you opt in:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->subscribeMentions();
```

A handler or agent class may declare the same thing with the `SubscribesToMentions` attribute:

```php
use Laravel\Converse\Attributes\SubscribesToMentions;

#[SubscribesToMentions]
final class SupportAgent
{
    // ...
}
```

While the agent works, Converse keeps the platform typing indicator alive — including the running tool's name on platforms that display status text — and posts the reply as one complete message when the run finishes. `Thread::stream()` remains available for manual streaming.

If a new message arrives on the thread while a run is in flight, Converse steers: the active run is cancelled before anything is posted and a replacement run starts with the earlier and new messages combined into one prompt.

### Overriding Agent Behavior

Pass ordinary handler classes after the agent to take over specific events manually. Handlers use the same contracts as classic bots and always take precedence over the agent — an event claimed by a handler never reaches the agent:

```php
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Command;

class SupportCommands implements HandlesCommands
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send('Commands are handled manually.');
    }
}

Converse::agent('support', SupportAgent::class, SupportCommands::class)
    ->connection('slack');
```

This is how reactions, actions, slash commands, message updates, and message deletions are supported on agent bots — implement their specialized handler contracts and respond manually. Implementing `HandlesMessages` claims every otherwise unmatched message, including messages that would otherwise reach the agent. `HandlesEvents` receives events with no specialized handler, and `HandlesFallback` remains the final fallback.

### Writing An Agent

Agents are ordinary Laravel AI agents:

```php
namespace App\Ai\Agents;

use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;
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
        return Converse::tools()
            ->messages()
            ->send()
            ->react();
    }
}
```

Converse combines debounced message text into one prompt, forwards incoming attachments as the matching Laravel AI file types, posts the completed reply back to the platform, and propagates failures so the queue job may be retried.

For agents implementing `RemembersConversations`, Converse starts and continues a conversation when the message author resolves to an authenticated application user. Conversation mappings are scoped to the bot, thread, and concrete agent class and persist until the thread is pruned. Unidentified authors are handled without Converse-managed durable memory.

You may provide a closure when agent construction depends on the message, thread, or identified user:

```php
use App\Models\User;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

Converse::agent(
    'support',
    fn (Message $message, Thread $thread, ?User $user): Agent =>
        SupportAgent::make(account: $user?->account),
)->connection('slack');
```

### Agent Tools

Converse provides three tools scoped to the active thread:

```php
return Converse::tools()
    ->messages()
    ->send()
    ->react();
```

The `messages` tool reads thread history and does not require approval. The `send` and `react` tools require approval by default. Trusted agents may disable approval explicitly:

```php
return Converse::tools()
    ->messages()
    ->send(requireApproval: false)
    ->react(requireApproval: false);
```

These tools cannot select another channel or thread. They read from the stored transcript, so they work on every platform, including Telegram and WhatsApp.

When an approved tool is requested, Converse sends a portable approval card and stores a single-use continuation bound to the bot, thread, requester, and pending tool calls. Approvals require an identified application user, an agent implementing `RemembersConversations`, and durable Laravel AI conversation storage.

### Testing Agents

Laravel AI and Converse fakes may be used together:

```php
SupportAgent::fake(['Hello!']);
$converse = Converse::fake();

Converse::incoming('support', $message);

SupportAgent::assertPrompted('hello');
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
      - app_mention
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
      - app_mentions:read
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

Configure the application using `SLACK_BOT_TOKEN` and `SLACK_SIGNING_SECRET`. Add the corresponding Slack scopes and event subscriptions when using private channels, group direct messages, or other restricted conversation types.

Create each slash command in Slack and point its request URL to the same Converse webhook. Slack's assistant typing status may require additional Slack application access.

### Telegram

Create a bot using [@BotFather](https://t.me/BotFather), then configure `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, and `TELEGRAM_WEBHOOK_SECRET_TOKEN`.

Register the webhook and every update type understood by the Telegram driver:

```bash
curl "https://api.telegram.org/bot$TELEGRAM_BOT_TOKEN/setWebhook" \
    -d "url=https://example.com/converse/support/telegram" \
    -d "secret_token=$TELEGRAM_WEBHOOK_SECRET_TOKEN" \
    -d 'allowed_updates=["message","edited_message","channel_post","edited_channel_post","callback_query","message_reaction"]'
```

The `message_reaction` update must be requested explicitly because Telegram excludes it by default. Telegram privacy mode may prevent plain group messages from reaching a bot.

During local development, remove the registered webhook and poll Telegram instead:

```bash
php artisan converse:listen
php artisan converse:listen support
php artisan converse:listen support --once
php artisan converse:listen support telegram
```

Without a bot argument, the command listens to every registered bot connection that implements `SupportsListening`. When a bot is given and exactly one of its connections implements `SupportsListening`, the connection argument is optional. Bots with several listening connections must name one explicitly. Telegram long-polls and persists its update offset in the configured cache store. Set `poll_timeout` on the connection to change Telegram's long-poll window.

Running `php artisan dev` automatically starts a `converse:listen` process for every bot connection that implements `SupportsListening`. Use `php artisan dev:list` to see the registered processes.

### WhatsApp

Converse uses the [WhatsApp Business Cloud API](https://developers.facebook.com/docs/whatsapp/cloud-api). It receives messages over HTTPS webhooks and does not require `converse:listen`.

#### Create a Meta App

1. Open [Meta for Developers](https://developers.facebook.com/apps), create a **Business** app, and add the **WhatsApp** product.
2. Open **WhatsApp > API Setup** and select or add the business phone number the bot will use.
3. Copy the **Phone Number ID** into `WHATSAPP_PHONE_NUMBER_ID`. This is the numeric ID shown by Meta, not the display phone number or WhatsApp Business Account ID.
4. Copy the temporary access token into `WHATSAPP_ACCESS_TOKEN` while developing.
5. Open **App Settings > Basic**, reveal the **App Secret**, and copy it into `WHATSAPP_APP_SECRET`.

The API Setup token expires and is only suitable for development. For production, create a System User in Meta Business Settings, grant it access to the WhatsApp app and account, and generate a permanent token with the required WhatsApp permissions.

#### Configure the Webhook

Choose a private, unpredictable string for the verification token and add it to the application environment:

```ini
WHATSAPP_ACCESS_TOKEN=...
WHATSAPP_APP_SECRET=...
WHATSAPP_VERIFY_TOKEN=replace-with-a-private-random-value
WHATSAPP_PHONE_NUMBER_ID=123456789012345
WHATSAPP_API_VERSION=v25.0
```

Then configure Meta:

1. Ensure the bot is registered in `routes/bot.php` with `->connection('whatsapp')`.
2. Open **WhatsApp > Configuration** in the Meta app dashboard.
3. Set the callback URL to the public Converse URL, such as `https://example.com/converse/support/whatsapp`.
4. Enter the exact value of `WHATSAPP_VERIFY_TOKEN` in Meta's **Verify token** field.
5. Verify and save the callback URL.
6. Under **Webhook fields**, subscribe to `messages`.

Meta first sends a `GET` request containing `hub.verify_token` and `hub.challenge`. Converse compares the token and returns the challenge. Event deliveries use `POST` and are accepted only when the `X-Hub-Signature-256` signature matches `WHATSAPP_APP_SECRET`.

The callback URL must be publicly reachable over HTTPS. During local development, expose the Laravel application with a secure tunnel and use its HTTPS URL in Meta. Point the tunnel at the same application serving the `/converse/{bot}/{connection}` route; WhatsApp has no polling mode.

After verification, send a message from an allowed test recipient to the test number shown under **WhatsApp > API Setup**. Meta limits development numbers to recipients added on that page. Production phone numbers must complete Meta's registration and business requirements.

#### Messages

WhatsApp conversations are direct messages identified by the customer's phone number. The driver supports text, Markdown, media attachments, locations, reactions, typing indicators, portable cards with up to three reply buttons, and portable selects rendered as list messages when possible. Incoming media is downloaded lazily from the Cloud API.

Outgoing text longer than 4,096 characters is sent as multiple messages. Cards containing only three or fewer eligible actions use native reply buttons, whose labels may contain at most 20 characters. Cards containing one select and no other actions use a native list with up to 10 options. Cards that cannot fit WhatsApp's native limits fall back to formatted text, including numbered select choices. Multiple attachments are sent as sequential media messages and the first eligible media item carries text of up to 1,024 characters as its caption.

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

## Testing

`Converse::fake()` replaces configured platform drivers with an in-memory fake. You may dispatch normalized events using `Converse::incoming()` and assert against outgoing behavior:

```php
use Laravel\Converse\Author;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\ThreadId;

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
    author: new Author('U1'),
    isDirectMessage: true,
));

$fake->assertSent('Hello, Taylor!');
```

The fake also provides `assertStreamed()`, `assertDirectMessageSent()`, `assertTemplateSent()`, and `assertMarkedAsRead()`:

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

Custom drivers should extend `Laravel\Converse\Drivers\Driver` and implement `verify`, `events`, `send`, and `edit`. The base driver provides the configured connection and platform names, plain user-ID mentions, and edit-based streaming. Once your concrete driver is implemented, register it using the `extend` method:

```php
use App\Converse\MatrixDriver;
use Laravel\Converse\Facades\Converse;

Converse::extend('matrix', fn ($app, array $config) => new MatrixDriver($config));
```

Add a `matrix` connection to `converse.connections` and bind bots to it using `->connection('matrix')`.

Optional platform capabilities are represented by contracts in `Laravel\Converse\Contracts\Drivers`:

| Contract | Capability | Slack | Telegram | WhatsApp | Behavior When Unsupported |
| --- | --- | :-: | :-: | :-: | --- |
| `SupportsAttachments` | Sending and resolving attachments | ✅ | ✅ | ✅ | Throws on send or resolution |
| `SupportsChannelInfo` | Channel metadata | ✅ | ✅ | ❌ | Returns `null` |
| `SupportsDirectMessages` | Opening direct conversations | ✅ | ✅ | ✅ | Throws |
| `SupportsEphemeralMessages` | Native ephemeral messages | ✅ | ❌ | ❌ | Attempts a direct-message fallback |
| `SupportsHistory` | Live history fallback for empty transcripts | ✅ | ❌ | ❌ | Falls back to the stored transcript |
| `SupportsInlineResponses` | Platform-specific webhook acknowledgement | ✅ | ❌ | ✅ | Returns `204 No Content` |
| `SupportsMessageDeletion` | Message deletion | ✅ | ✅ | ❌ | Throws |
| `SupportsMessageEditing` | Message editing | ✅ | ✅ | ❌ | Throws |
| `SupportsListening` | A persistent inbound connection | ❌ | ✅ | ❌ | Listen command reports no supported connection |
| `SupportsReadReceipts` | Marking messages as read | ❌ | ❌ | ✅ | Throws |
| `SupportsReactions` | Adding and removing reactions | ✅ | ✅ | ✅ | Throws |
| `SupportsTemplates` | Approved message templates | ❌ | ❌ | ✅ | Throws |
| `SupportsTyping` | Typing indicators | ✅ | ✅ | ✅ | Does nothing |

Override `mention()` when the platform has special mention syntax. Override `stream()` when it offers native streaming; otherwise the base driver sends a placeholder and edits it as text arrives.

## Contributing

Thank you for considering contributing to Converse! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code Of Conduct

To ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/converse/security/policy) for information about reporting security vulnerabilities.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
