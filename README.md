<p align="center"><img src="/art/logo.svg" alt="Logo Laravel Converse"></p>

<p align="center">
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/dt/laravel/converse" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/v/laravel/converse" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/l/laravel/converse" alt="License"></a>
</p>

## Introduction

Laravel Converse provides an expressive, fluent interface for connecting Laravel applications to Slack, Telegram, and Discord. Incoming platform events are normalized into consistent message, action, reaction, and command objects, while outgoing messages may use portable cards that are rendered for each platform.

Bots are defined using a fluent routing API. Closures and invokable classes handle direct messages, mentions, subscribed threads, message patterns, button actions, reactions, and slash commands, while custom platform drivers may be registered using a Socialite-style extension API.

All Converse state, including subscriptions, thread state, locks, deduplication markers, and Telegram history, is stored in a configurable cache store. Webhook requests are verified and acknowledged immediately, while event processing is performed by your application's queue workers.

Converse also offers an optional integration with the [Laravel AI SDK](https://github.com/laravel/ai), allowing an AI agent to answer on behalf of a bot. That integration is entirely optional and is documented in [Integrating Laravel AI](#integrating-laravel-ai).

## Installation

You may install Converse using the Composer package manager:

```bash
composer require laravel/converse
```

After installing Converse, you should publish its configuration and bot route files:

```bash
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-bots
```

## Configuration

The published `config/converse.php` file contains the credentials for each chat platform, as well as the cache, queue, streaming, and thread-processing options used by Converse. All platform credentials may be configured using environment variables.

| Key | Environment Variable | Default | Description |
| --- | --- | --- | --- |
| `connections` | `SLACK_*`, `TELEGRAM_*`, `DISCORD_*` | Three connections | Named platform connections and their credentials. |
| `cache.store` | `CONVERSE_CACHE_STORE` | Application default | Cache store used for subscriptions, thread state, locks, deduplication, and Telegram history. |
| `queue.connection` | `CONVERSE_QUEUE_CONNECTION` | Application default | Queue connection used to process inbound events. |
| `queue.queue` | `CONVERSE_QUEUE` | Application default | Queue name used to process inbound events. |
| `streaming.interval` | `CONVERSE_STREAM_INTERVAL` | `1000` | Minimum milliseconds between streamed message edits. |
| `attachments.max_size` | `CONVERSE_ATTACHMENT_MAX_SIZE` | `20971520` | Maximum bytes downloaded for an inbound attachment. |
| `attachments.timeout` | `CONVERSE_ATTACHMENT_TIMEOUT` | `30` | Seconds allowed for an attachment download. |
| `emoji` | | `[]` | Workspace emoji mapped to their per-platform formats. |
| `processing.concurrency.debounce` | `CONVERSE_DEBOUNCE` | `1500` | Milliseconds to group incoming messages before handling a thread. |
| `processing.concurrency.lock_seconds` | `CONVERSE_LOCK_SECONDS` | `90` | Seconds a thread lock is held while a handler runs. |
| `processing.concurrency.wait_seconds` | `CONVERSE_LOCK_WAIT_SECONDS` | `60` | Seconds to wait for a busy thread lock. |
| `processing.approval_ttl` | `CONVERSE_APPROVAL_TTL` | `3600` | Seconds a pending tool approval remains valid. |

Once your platform credentials have been configured, you may define your application's bots in the `routes/bots.php` file.

## Defining Bots

A bot is given a name, bound to one or more configured connections, and given handlers for the events it cares about. Handlers may be closures or invokable classes:

```php
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Reaction;
use Laravel\Converse\Thread;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->onDirectMessage(function (Message $message, Thread $thread): void {
        $thread->send('Hello! Mention me in a channel or use /status.');
    })
    ->onMention(function (Message $message, Thread $thread): void {
        $thread->subscribe();

        $thread->send(
            Card::make('Support thread started')
                ->text('I will respond to new messages in this thread.')
                ->actions(
                    Button::make('create-ticket')->label('Create ticket')->primary(),
                    Button::make('stop-support')->label('Stop')->danger(),
                )
                ->fallback('Support thread started'),
        );
    })
    ->onSubscribedMessage(ContinueSupportConversation::class)
    ->onMessage('/^ticket\s+#?(\d+)$/i', ShowTicket::class)
    ->onAction('create-ticket', CreateTicket::class)
    ->onAction('stop-support', function (Action $action, Thread $thread): void {
        $thread->unsubscribe();
        $thread->sendEphemeral('This thread is no longer subscribed.');
    })
    ->onReaction([Emoji::ThumbsUp, Emoji::ThumbsDown], function (Reaction $reaction, Thread $thread): void {
        $thread->putState('last_feedback', $reaction->emoji);
    })
    ->onCommand('/status', function (Command $command, Thread $thread): void {
        $thread->sendEphemeral('All support systems are operational.');
    })
    ->fallback(function (Message|Action|Reaction|Command|ModalSubmission|ModalClosed $event, Thread $thread): void {
        $thread->sendEphemeral('I could not handle that request.');
    });
```

Handlers receive the event first and the active `Thread` second. The example above demonstrates every routing hook, portable cards, subscriptions, ephemeral messages, and thread state. A thread must be subscribed before subsequent messages are passed to an `onSubscribedMessage` handler.

Class handlers are normal invokable application classes. Laravel resolves them from the container, so dependencies may be type-hinted in the constructor:

```php
namespace App\Converse;

use Laravel\Converse\Message;
use Laravel\Converse\Thread;

final class ContinueSupportConversation
{
    public function __invoke(Message $message, Thread $thread): void
    {
        $thread->send("We received: {$message->text}");
    }
}
```

The `connection` method accepts one or more configured connection names. The built-in connections are named `slack`, `telegram`, and `discord` by default.

Each connection of a bot receives webhooks at `POST /converse/{bot}/{connection}`. Requests are verified using that connection's own signing credentials, acknowledged immediately, and processed on your queue. Events within the same thread are serialized using a configurable cache lock, and deduplication is recorded after processing succeeds.

### Routing Events

Actions, reactions, and commands are routed by their identifier. Messages are matched against the message handlers in the following order, and the first handler that matches receives the message:

1. `onDirectMessage()`, when the message was sent in a direct conversation.
2. `onSubscribedMessage()`, when the thread has been subscribed.
3. `onMention()`, when the message mentions the bot.
4. `onMessage()`, in the order the patterns were registered.

Messages sent by a bot are never routed. Any event that no handler matched is passed to the `fallback` handler, and events without a fallback handler are discarded.

### Handler Classes

Closures are convenient for short handlers, but a bot with many handlers is better expressed as a class. Generate one with the `make:bot` command:

```shell
php artisan make:bot SupportBot
```

The generated class lives in `app/Bots`. Implement a contract for each kind of event the bot responds to, and your editor will write the method signature for you:

```php
namespace App\Bots;

use Laravel\Converse\Action;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Message;

class SupportBot implements HandlesActions, HandlesCommands, HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $thread = $message->thread();

        $thread->subscribe();

        $thread->send('How can I help?');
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

A command's leading slash is stripped before routing, so `/status` is matched as `status`.

Attach the class to a bot with the `handledBy` method:

```php
Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->handledBy(SupportBot::class);
```

The available contracts are `HandlesMentions`, `HandlesDirectMessages`, `HandlesSubscribedMessages`, `HandlesMessages`, `HandlesCommands`, `HandlesActions`, `HandlesReactions`, `HandlesModals`, and `HandlesFallback`. Every method receives a single event object, and `thread()` resolves the thread the event belongs to.

`HandlesCommands`, `HandlesActions`, `HandlesReactions`, `HandlesMessages`, and `HandlesModals` receive every event of their kind. Registering a handler by identifier takes precedence over them, so a class may be combined with individual handlers, which also accept a class and method:

```php
Converse::bot('support')
    ->connection('slack')
    ->handledBy(SupportBot::class)
    ->onCommand('/deploy', [DeployBot::class, 'handleCommand']);
```

### Event Objects

Each handler receives one of the following event objects. Every event carries the `threadId` it belongs to, its `author`, the platform's own identifier for the event, and the untouched platform payload in `raw`:

| Class | Properties |
| --- | --- |
| `Message` | `threadId`, `text`, `author`, `isMention`, `isDirectMessage`, `id`, `raw`, `attachments` |
| `Action` | `threadId`, `actionId`, `author`, `value`, `messageId`, `id`, `raw` |
| `Reaction` | `threadId`, `emoji`, `author`, `messageId`, `id`, `raw` |
| `Command` | `threadId`, `command`, `author`, `text`, `id`, `raw` |
| `ModalSubmission` | `threadId`, `modalId`, `author`, `values`, `metadata`, `viewId`, `id`, `raw` |
| `ModalClosed` | `threadId`, `modalId`, `author`, `metadata`, `viewId`, `cleared`, `id`, `raw` |
| `Author` | `id`, `name`, `username`, `isBot`, `raw` |
| `ThreadId` | `connection`, `channel`, `thread` |

Every event's `thread` method returns the `Thread` it belongs to, so a handler that only needs the thread may accept the event alone. The `Message`, `ModalSubmission`, and `ModalClosed` objects' `user` methods return the application user the author maps to, while the `Reaction` object's `is` method compares its emoji across platform formats. A `ThreadId` may be cast to a string and restored using `ThreadId::decode()`, which makes it safe to store on your own models or queue payloads.

Posting a message returns a `SentMessage` containing the `threadId`, the platform's message `id`, and the `raw` platform response. It may be passed to the thread's `edit` and `react` methods:

```php
 $sent = $thread->send('Working on it...');

$thread->react($sent, Emoji::Eyes);
$thread->edit($sent, 'All done!');
```

### Modal Forms

Slack and Discord bots may open a modal directly from a button action or slash command. Modal opening happens during webhook acknowledgement because platform trigger identifiers expire within seconds; modal factories must therefore remain fast. Valid submissions and close notifications are handled on the configured queue like other Converse events.

```php
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\SelectInput;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\Thread;

$feedback = Modal::make('feedback', 'Send feedback')
    ->submitLabel('Send')
    ->closeLabel('Cancel')
    ->notifyOnClose()
    ->metadata('support-home')
    ->inputs(
        TextInput::make('comment', 'Comment')
            ->placeholder('How can we improve?')
            ->multiline()
            ->maxLength(500),
        SelectInput::make('priority', 'Priority')->options(
            SelectOption::make('high', 'High'),
            SelectOption::make('normal', 'Normal'),
            SelectOption::make('low', 'Low'),
        ),
    );

Converse::bot('support')
    ->connection('slack', 'discord')
    ->openModalOnAction('open-feedback', $feedback)
    ->openModalOnCommand('/feedback', $feedback)
    ->onModalSubmit('feedback', function (ModalSubmission $submission, Thread $thread): void {
        $thread->send("Feedback received: {$submission->values['comment']}");
    })
    ->onModalClose('feedback', RecordFeedbackCancellation::class);
```

A modal trigger may also receive a closure that returns a `Modal`. Converse injects the triggering `$action` or `$command`, its generic `$event` alias, and the identified `$user`. Modal metadata is preserved through submissions and closes. Use `raw('slack', [...])` or `raw('discord', [...])` for platform-specific presentation; Converse always preserves its routing identifiers.

Available inputs are `TextInput`, `DateInput`, `NumberInput`, `SelectInput`, `RadioSelect`, and Slack's `ExternalSelect`. Inputs are required by default and expose fluent methods for their applicable placeholder, initial value, optional state, multiline mode, length, numeric range, decimal, and selection options.

| Capability | Slack | Discord | Telegram |
| --- | --- | --- | --- |
| Text, static select, and radio inputs | Yes | Yes | No native modals |
| Date and number inputs | Yes | No | No native modals |
| Submission handlers | Yes | Yes | No native modals |
| Close handlers | Yes | No platform event | No native modals |
| Inline validation responses | Yes | No platform protocol | No native modals |
| External option loading | Yes | No | No native modals |

Slack validation runs synchronously before a valid submission is queued. Return an errors array keyed by input ID, or a `ModalResponse` when clearing, updating, or pushing a view:

```php
use Laravel\Converse\Modals\ModalResponse;

Converse::bot('support')->validateModal(
    'feedback',
    fn (ModalSubmission $submission): ?ModalResponse =>
        strlen($submission->values['comment'] ?? '') < 10
            ? ModalResponse::errors(['comment' => 'Please provide at least 10 characters.'])
            : null,
);
```

Slack external selects load their choices from the same webhook. Configure that URL as Slack's Options Load URL, then register the input ID:

```php
use Laravel\Converse\Modals\ExternalSelect;
use Laravel\Converse\OptionsLoad;

$modal->inputs(
    ExternalSelect::make('assignee', 'Assignee')
        ->placeholder('Search people')
        ->minQueryLength(1),
);

Converse::bot('support')->onOptionsLoad(
    'assignee',
    fn (OptionsLoad $event): array => User::query()
        ->where('name', 'like', "%{$event->query}%")
        ->limit(100)
        ->get()
        ->map(fn (User $user) => SelectOption::make((string) $user->id, $user->name))
        ->all(),
    modalId: 'feedback',
);
```

An options loader may return `SelectOption` objects or grouped `OptionGroup` objects. It runs inline and must finish within Slack's three-second response window.

### Emoji

Platforms name emoji differently: Slack uses shortcodes such as `thumbsup`, while Telegram and Discord use unicode characters. The `Laravel\Converse\Emoji` enum covers the common set and is translated to the right format for each platform, both when registering `onReaction()` handlers and when reacting:

```php
$thread->react($message, Emoji::Rocket);

if ($reaction->is(Emoji::ThumbsUp)) {
    // ...
}
```

Any string is still accepted for custom or workspace emoji, with or without wrapping colons:

```php
$thread->react($message, ':unicorn_face:');
```

Workspace emoji that need a different format on each platform may be mapped in the `emoji` configuration key, or registered from a service provider:

```php
Emoji::register([
    'unicorn' => ['slack' => 'unicorn_face', 'unicode' => '🦄'],
    'company_logo' => ['slack' => 'company', 'unicode' => '🏢'],
]);
```

Registered emoji resolve from any of their formats, so `onReaction('unicorn')` matches the Slack `unicorn_face` reaction and the Discord `🦄` reaction alike. `Emoji::shortcode()` and `Emoji::unicode()` return the format for a given platform when composing message text yourself.

### Thread State

Threads carry arbitrary state that is scoped to the connection, channel, and thread, and stored in the configured cache store:

```php
$thread->putState('step', 'awaiting-order-number');

$thread->state('step');
$thread->state();
$thread->forgetState('step');
```

Subscriptions are stored the same way. A subscribed thread continues to route its messages to the `onSubscribedMessage` handler until it is unsubscribed:

```php
$thread->subscribe();
$thread->isSubscribed();
$thread->unsubscribe();
```

The thread's `typing` method displays the platform's typing indicator until the bot replies, and `supportsReactions` reports whether the underlying platform accepts reactions.

### Resolving Users

You may define how platform authors are mapped to your application's users in a service provider:

```php
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;

Converse::resolveUsersUsing(function (Author $author, string $connection) {
    return User::where('slack_user_id', $author->id)->first();
});
```

The second argument is the connection the event arrived on, which lets one resolver serve every platform:

```php
Converse::resolveUsersUsing(function (Author $author, string $connection) {
    return match ($connection) {
        'slack' => User::where('slack_user_id', $author->id)->first(),
        'telegram' => User::where('telegram_user_id', $author->id)->first(),
        default => null,
    };
});
```

Every event, along with the thread and the bot handling it, then exposes the resolved user, or `null` when the author could not be identified:

```php
$user = $message->user();
$user = $thread->user();
$user = $this->bot->user();
```

### Controlling Overlapping Messages

Converse waits a short debounce window before processing a thread, then invokes the handler once with the latest message and provides the earlier ones through an optional `MessageContext` argument. Messages that arrive while a handler is running are grouped the same way and drained as soon as it finishes:

```php
use Laravel\Converse\Concurrency\MessageContext;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

Converse::bot('support')
    ->connection('telegram')
    ->onDirectMessage(function (Message $message, Thread $thread, MessageContext $context): void {
        $messages = [...$context->skipped, $message];
        $thread->send(collect($messages)->pluck('text')->implode("\n\n"));
    });
```

The window is expressed in milliseconds and may be overridden per bot. Set it to `0` to process each message as soon as it arrives:

```php
Converse::bot('support')->debounce(1500);
```

Handler and agent execution is serialized using the thread's cache lock. Actions, reactions, and commands are always processed individually. Agents receive the skipped and latest message text as one prompt, separated by blank lines.

Application-wide defaults are configured under `processing.concurrency`:

```php
'processing' => [
    'concurrency' => [
        'debounce' => env('CONVERSE_DEBOUNCE', 1500),
        'lock_seconds' => env('CONVERSE_LOCK_SECONDS', 90),
        'wait_seconds' => env('CONVERSE_LOCK_WAIT_SECONDS', 60),
    ],
],
```

Production applications running multiple queue workers or application nodes must use a shared cache store that supports atomic locks.

### Configuring Connections

Like Laravel's `database.php` configuration file, the `connections` array may contain multiple named connections for the same platform:

```php
'connections' => [
    'slack' => ['driver' => 'slack', 'bot_token' => env('SLACK_BOT_TOKEN'), ...],
    'slack-hr' => ['driver' => 'slack', 'bot_token' => env('SLACK_HR_BOT_TOKEN'), ...],
],
```

Each connection is configured with its own webhook URL, so a bot serving two Slack workspaces would register `/converse/support/slack` with one and `/converse/support/slack-hr` with the other. Since the URL names the connection, every request is verified using exactly one set of credentials.

### Using Multiple Platforms

A bot may serve several platforms while sharing the same handlers. The `connection` method accepts one or more configured connection names:

```php
Converse::bot('support')->connection('slack', 'telegram', 'discord');

Converse::bot('sales')->connection(['slack', 'telegram']);
```

Each of those connections is given its own webhook URL: `/converse/support/slack`, `/converse/support/telegram`, and `/converse/support/discord`. Every chat platform is configured with a single webhook URL of its own, so naming the connection in the URL costs nothing and removes any guesswork about which connection received a request.

The connection segment may be omitted when a bot is bound to exactly one connection, which makes `/converse/support` a convenient shorthand. Requests that omit the segment for a bot bound to several connections, or that name a connection the bot is not bound to, receive a `404` response.

The thread's `connection` method returns its configured connection name, while the `platform` method returns the underlying driver name:

```php
if ($thread->platform() === 'slack') {
    // ...
}
```

The `platform` method reports the driver type rather than its configured connection name. The exact connection name is available through `$thread->connection()` and `$thread->threadId->connection`, and is used to isolate thread state, subscriptions, locks, and deduplication.

## Sending Messages

```php
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;

$thread->send(
    Card::make('Refund request')
        ->subtitle('Review required')
        ->image('https://example.com/refunds/1042.png', 'Refund receipt')
        ->text('**Order #1042** - $49.00')
        ->fields(['Customer' => 'Jane', 'Plan' => 'Pro'])
        ->actions(
            Button::make('approve-refund')->label('Approve')->value($order->id)->primary(),
            Button::make('deny-refund')->label('Deny')->danger(),
        )
        ->fallback('Refund request for order #1042'),
);
```

Cards use native platform presentation while preserving the same information and actions:

| Card feature | Slack | Discord | Telegram |
| --- | --- | --- | --- |
| Title and subtitle | Header and context blocks | Accented embed title and description | Escaped bold and italic HTML |
| Header image | Image block | Embed image | Not natively included in text cards |
| Fields | Compact fields, split every 10 | Adaptive inline fields | Spacious labeled sections |
| Actions | Block Kit action row | Rows of up to 5 buttons | Rows of up to 2 styled buttons |

Card text supports basic `**bold**`, `_italic_`, `~~strikethrough~~`, and inline-code formatting where the platform supports it. Dynamic titles, subtitles, field labels, and field values are escaped for Telegram. Use the standalone `Markdown` API for document-like rich messages.

Portable cards support at most 25 fields and 25 actions. Action IDs must be non-empty and cannot contain `|`, because Discord and Telegram encode the action ID and optional value together. Converse validates Slack, Discord, and Telegram callback limits before sending instead of relying on a platform API error.

When the portable set is not enough, bypass presentation rendering for one platform: `Card::make()->fallback('Notification text')->raw('slack', ['blocks' => [...]])`. Raw Slack payloads receive the card fallback when `text` is omitted, and Converse always owns transport fields such as the channel, thread, recipient, and message timestamp.

### Markdown

Use `Markdown` when a reply contains standard Markdown. Converse sends it through each platform's Markdown renderer: Slack receives its native `markdown_text`, while Telegram and Discord receive their native Markdown content.

```php
use Laravel\Converse\Markdown;

$thread->send(Markdown::make('**Deployment complete**\n\nSee the [release notes](https://example.com/releases).'));

$thread->send(Markdown::join([
    Markdown::bold('Important'),
    Markdown::italic('Review the migration before deploying.'),
    Markdown::codeBlock('php artisan migrate --force', 'bash'),
]));
```

`Markdown::bold`, `italic`, `strikethrough`, `inlineCode`, `codeBlock`, `link`, and `blockquote` create standard Markdown fragments. `Markdown::join` combines strings and fragments with a newline by default.

### Attachments

Incoming files arrive on the message as `Attachment` objects. Nothing is downloaded until you read the contents, so queued handlers stay cheap:

```php
$bot->onSubscribedMessage(function (Message $message, Thread $thread) {
    foreach ($message->attachments as $attachment) {
        $attachment->type;      // AttachmentType::Image
        $attachment->name;      // photo.jpg
        $attachment->mimeType;  // image/jpeg
        $attachment->size;      // bytes
        $attachment->width;
        $attachment->height;

        $contents = $attachment->contents();

        $path = $attachment->store(directory: 'converse', disk: 'local');
    }
});
```

Downloads are bounded by `converse.attachments.max_size` and `converse.attachments.timeout` as they stream, not by the size the platform claims. Platform file identifiers and authenticated URLs stay internal to the attachment.

Outgoing files pass to `post` alongside the message content:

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

The type is inferred from the file name so each platform picks its own upload endpoint. Override it when the name is not enough:

```php
use Laravel\Converse\AttachmentType;

Attachment::fromStorage('voice.bin')->as(AttachmentType::Audio);
Attachment::fromStorage('clip.bin')->as(AttachmentType::Video);
Attachment::fromStorage('diagram.bin')->as(AttachmentType::Image);
```

Attachments on an inbound message are forwarded to an attached Laravel AI agent automatically, converted to the matching `Laravel\Ai\Files` type.

Custom drivers opt in by implementing `Laravel\Converse\Contracts\SupportsAttachments`. Posting attachments to a driver that does not implement it throws.

### Posting Without An Inbound Event

Handlers receive their thread automatically. To post from a job, command, or controller, resolve a thread from a connection and channel:

```php
use Laravel\Converse\Facades\Converse;

Converse::thread('slack', 'C123')->post('The nightly deploy finished.');

Converse::thread('slack', 'C123', '1700000000.000100')->post('Replying in an existing thread.');
```

The returned `Thread` is the same object handlers receive, so subscriptions, state, streaming, and history are all available. A `ThreadId` recorded earlier may be reused directly with `Converse::threadFor($threadId)`.

### Direct Messages

Open a direct message using a configured connection and a platform user ID, then use the returned thread normally:

```php
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;

$thread = Converse::sendDirectMessage('slack', 'U123456');

$thread->send('Your report is ready.');

Converse::sendDirectMessage('slack', new Author('U123456'))
    ->post('This uses an author from an incoming event.');
```

`sendDirectMessage` opens or resolves the conversation and returns its thread; it does not post until `post`, `stream`, or another thread operation is called. An `Author` from an incoming event may be passed instead of its ID. The connection remains explicit so applications with multiple platforms or multiple accounts on one platform always use the intended credentials.

Slack opens or resumes the conversation using `conversations.open`, and Discord uses its Create DM endpoint. Telegram uses the user ID as the private chat ID and cannot deliver until that user has started a conversation with the bot. The returned thread reports `$thread->isDirectMessage()` as `true` and supports cards, attachments, streaming, state, and history like any other thread.

### Laravel Notifications

Converse includes a custom Laravel notification channel. Return its class from the notification's `via` method and provide the message using `toConverse`:

```php
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Notifications\ConverseChannel;

public function via(object $notifiable): array
{
    return [ConverseChannel::class];
}

public function toConverse(object $notifiable): Card|string
{
    return Card::make('Invoice paid')
        ->text("Invoice #{$this->invoice->id} has been paid.");
}
```

Route notifications from the notifiable model to either a direct message or an existing thread:

```php
use Illuminate\Notifications\Notification;
use Laravel\Converse\Notifications\DirectMessageRoute;
use Laravel\Converse\ThreadId;

public function routeNotificationForConverse(Notification $notification): DirectMessageRoute|ThreadId
{
    return DirectMessageRoute::make('slack', $this->slack_user_id);

    // return new ThreadId('slack', 'C123', '1700000000.000100');
}
```

Attachments use a `ConverseMessage` envelope:

```php
use Laravel\Converse\Attachment;
use Laravel\Converse\Notifications\ConverseMessage;

public function toConverse(object $notifiable): ConverseMessage
{
    return ConverseMessage::make('Your receipt is attached.')->attach(
        Attachment::fromStorage("receipts/{$this->invoice->id}.pdf"),
    );
}
```

On-demand notifications use the `converse` routing key:

```php
use Illuminate\Support\Facades\Notification;
use Laravel\Converse\Notifications\DirectMessageRoute;
use Laravel\Converse\ThreadId;

Notification::route('converse', DirectMessageRoute::make('telegram', '123456789'))
    ->notify(new InvoicePaid($invoice));

Notification::route('converse', new ThreadId('slack', 'C123'))
    ->notify(new DeploymentCompleted());
```

Implement Laravel's `ShouldQueue` contract on the notification when delivery should be queued. Converse does not dispatch a second delivery job; Laravel retains control of delays, middleware, retries, `NotificationSent`, and `NotificationFailed`. A successful channel send returns the resulting `SentMessage` to Laravel notification events and `afterSending` hooks.

```php
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class InvoicePaid extends Notification implements ShouldQueue
{
    use Queueable;

    // ...
}
```

## Streaming Responses

The thread's `stream` method accepts a string, an iterable of text deltas, or a Laravel AI streamed response. Converse posts a placeholder message and edits it at the interval configured by `converse.streaming.interval`, repairing incomplete Markdown while the response is being generated.

Slack's native streaming API is used when available. Other drivers fall back to throttled message edits.

## Integrating Laravel AI

Everything above works without any AI involvement. When you would like an agent to answer on behalf of a bot, Converse provides a transport integration for Laravel AI agents. The agent remains responsible for its instructions, model, memory, and tools, while Converse manages platform routing, conversation mapping, response streaming, and tool approvals.

Agents and agent tools require the [Laravel AI SDK](https://github.com/laravel/ai), which you may install separately:

```bash
composer require laravel/ai
```

### Attaching An Agent

The bot's `agent` method attaches an agent to every connection the bot serves:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->agent(SupportAgent::class);
```

Direct messages invoke the agent automatically. Mentions invoke the agent and subscribe the thread, allowing subsequent messages in the same thread to continue invoking it. Automatic mention subscriptions may be disabled using `agent(SupportAgent::class, subscribe: false)`.

An agent may be combined with ordinary handlers. Explicit handlers always win, so a bot may answer its slash commands, button actions, and known message patterns itself while leaving everything else to the agent:

```php
Converse::bot('support')
    ->connection('slack')
    ->onCommand('/status', ShowStatus::class)
    ->onAction('create-ticket', CreateTicket::class)
    ->agent(SupportAgent::class);
```

### Writing An Agent

Agents are plain Laravel AI agents and require nothing from Converse:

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

A fresh agent instance is resolved from Laravel's container for each event, so agents may type-hint their own dependencies. Converse consumes the complete Laravel AI stream. Text deltas are relayed to the platform, non-text events remain available on the completed response, and stream errors propagate so the queued job may be retried.

### Agent Memory

For agents that implement Laravel AI's `RemembersConversations` contract, Converse starts the AI conversation when the first message from an [resolved user](#resolving-users) is received and continues that conversation for subsequent messages in the same platform thread. Unidentified authors are handled without durable AI memory.

If an agent requires tenant-specific construction, you may provide a closure instead of a class name:

```php
use App\Models\User;
use Laravel\Ai\Contracts\Agent;

Converse::bot('support')
    ->connection('slack')
    ->agent(
        fn (?User $user): Agent => SupportAgent::make(account: $user?->account),
    );
```

The closure may receive the identified application user as `$user`, along with `Message` and `Thread` arguments when needed.

### Platform Tools

Converse provides optional Laravel AI tools that are scoped to the thread currently invoking the agent:

```php
public function tools(): iterable
{
    return Converse::tools()
        ->messages()
        ->send()
        ->react();
}
```

The `messages` tool is read-only and runs immediately. The `send` and `react` tools require approval by default. Approval may be disabled explicitly when the agent is trusted to perform the operation without confirmation:

```php
return Converse::tools()
    ->messages()
    ->send(requireApproval: false)
    ->react(requireApproval: false);
```

Platform tools do not expose channel or thread selectors and may only operate on the active Converse thread.

### Tool Approvals

Tool approvals are handled automatically for bots configured using the `agent` method. Converse sends a portable approval card and stores a short-lived continuation that is bound to the bot, thread, requester, and pending tool calls. When the original requester approves or rejects the request, the continuation is consumed and the Laravel AI conversation is resumed.

Tool approvals require an identified application user and Laravel AI's durable conversation storage.

### Testing Agents

Laravel AI and Converse fakes compose without replacing one another:

```php
SupportAgent::fake(['Hello!']);
$converse = Converse::fake();

Converse::incoming('support', $message);

SupportAgent::assertPrompted('hello');
$converse->assertStreamed('Hello!');
```

## Retrieving Message History

The thread's `messages` method retrieves messages from the current platform thread. Slack and Discord retrieve history using their platform APIs. Since Telegram does not provide a history API for bots, the Telegram driver stores its history in the configured cache store.

Drivers that do not implement `SupportsHistory` return an empty iterable. Converse itself does not require database migrations, though durable agent memory and tool approval continuations require Laravel AI's conversation tables.

## Configuring Platforms

### Slack

You may create a Slack application at <https://api.slack.com/apps> using the following manifest:

```yaml
display_information:
  name: Support Bot
features:
  bot_user:
    display_name: support
settings:
  event_subscriptions:
    request_url: https://example.com/converse/support/slack
    bot_events: [app_mention, message.im, message.channels, reaction_added]
  interactivity:
    is_enabled: true
    request_url: https://example.com/converse/support/slack
oauth_config:
  scopes:
    bot: [app_mentions:read, chat:write, channels:history, im:history, im:write, reactions:read, reactions:write, commands]
```

After creating the application, set the `SLACK_BOT_TOKEN` and `SLACK_SIGNING_SECRET` environment variables.

### Telegram

After creating a bot using [@BotFather](https://t.me/BotFather), set the `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, and `TELEGRAM_WEBHOOK_SECRET_TOKEN` environment variables. You may then register the Converse webhook with Telegram:

```bash
curl "https://api.telegram.org/bot$TELEGRAM_BOT_TOKEN/setWebhook" \
    -d "url=https://example.com/converse/support/telegram" \
    -d "secret_token=$TELEGRAM_WEBHOOK_SECRET_TOKEN" \
    -d 'allowed_updates=["message","callback_query","message_reaction"]'
```

The `allowed_updates` option must include `message_reaction` when your bot registers reaction handlers, since Telegram excludes reaction events by default.

During local development, you may poll Telegram instead of registering a webhook:

```bash
php artisan converse:poll support
```

The command polls the bot's first driver that implements `SupportsPolling`.

### Discord

You may create a Discord application using the [Discord Developer Portal](https://discord.com/developers/applications). Configure the application's public key, application ID, and bot token using the `DISCORD_PUBLIC_KEY`, `DISCORD_APPLICATION_ID`, and `DISCORD_BOT_TOKEN` environment variables.

The application's Interactions Endpoint URL should point to your bot's Converse webhook, such as `https://example.com/converse/support/discord`. Converse defers Discord interactions within Discord's three-second response window and processes them on your queue.

## Testing

The `Converse::fake` method replaces configured platform drivers with an in-memory fake. Incoming events may then be dispatched using the `Converse::incoming` method:

```php
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;

$fake = Converse::fake();

Converse::bot('support')
    ->connection('slack')
    ->onDirectMessage(function (Message $message, Thread $thread): void {
        $thread->send("Hello, {$message->text}!");
    });

Converse::incoming('support', new Message(
    threadId: new ThreadId('slack', 'C123'),
    text: 'Taylor',
    author: new Author('U1'),
    isDirectMessage: true,
));

$fake->assertSent('Hello, Taylor!');

Converse::sendDirectMessage('slack', 'U1')->post('Your report is ready.');

$fake->assertDirectMessageSent('slack', 'U1', 'Your report is ready.');
```

The fake also provides `assertStreamed` and `assertNothingSent`. Laravel's `Notification::fake()` verifies that an application dispatched a notification, but it does not execute custom channels. Use `Converse::fake()` with the real notification dispatcher when testing rendered content and destination routing.

## Custom Drivers

Custom drivers should extend `Laravel\Converse\Drivers\Driver` and implement the `verify`, `events`, `send`, and `edit` methods. The base driver provides access to the configured instance name, platform, credentials, and streaming through throttled message edits:

```php
use Laravel\Converse\Contracts\SupportsHistory;
use Laravel\Converse\Contracts\SupportsTyping;
use Laravel\Converse\Drivers\Driver;

class WhatsAppDriver extends Driver implements SupportsHistory, SupportsTyping
{
    // ...
}

Converse::extend('whatsapp', fn ($app, array $config) => new WhatsAppDriver($config));
```

Add a `'whatsapp'` connection under `converse.connections` and bind bots to it with `->connection('whatsapp')`.

Optional platform capabilities are represented by contracts in the `Laravel\Converse\Contracts` namespace. A custom driver should implement only the capabilities supported by its platform:

| Contract | Method | Behavior when unsupported |
| --- | --- | --- |
| `SupportsStreaming` | `stream()` | Implemented by the base class; override for native streaming |
| `SupportsEphemeralMessages` | `sendEphemeral()` | A normal message |
| `SupportsTyping` | `typing()` | Nothing |
| `SupportsHistory` | `messages()` | An empty history |
| `SupportsReactions` | `react()` | An exception |
| `SupportsAttachments` | `sendAttachments()` and `attachment()` | An exception |
| `SupportsDirectMessages` | `openDirectMessage()` | An exception |
| `SupportsInlineResponses` | `respond()` | A `204 No Content` webhook response |
| `SupportsModals` | Modal trigger, lifecycle, and response methods | Modal registrations are ignored by that platform |
| `SupportsExternalOptions` | `optionsLoad()` and `respondToOptions()` | Dynamic select inputs are unsupported |
| `SupportsPolling` | `updates()` | `converse:poll` reports the bot cannot be polled |

A custom driver only ever receives requests for the connection named in its webhook URL, so `verify` may assume the request was addressed to its own credentials.

Slack implements `SupportsTyping` through its AI assistant status API. Calling `$thread->typing()` in a Slack thread displays "is thinking..." until the bot replies. Telegram and Discord display their native typing indicators.

## Contributing

Thank you for considering contributing to Converse! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/converse/security/policy) on how to report security vulnerabilities.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
