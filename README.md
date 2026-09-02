# Laravel Converse

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Slack](#slack)
    - [Telegram](#telegram)
    - [Webhooks](#webhooks)
- [Defining Bots](#defining-bots)
    - [Creating Handlers](#creating-handlers)
    - [Handler Contracts](#handler-contracts)
    - [Message Routing](#message-routing)
    - [Subscriptions](#subscriptions)
    - [Debouncing](#debouncing)
- [Bot Events](#bot-events)
    - [Messages](#messages)
    - [Commands](#commands)
    - [Actions](#actions)
    - [Reactions](#reactions)
- [Interacting With Threads](#interacting-with-threads)
    - [Sending Messages](#sending-messages)
    - [Editing and Deleting Messages](#editing-and-deleting-messages)
    - [Ephemeral Messages](#ephemeral-messages)
    - [Reactions and Typing Indicators](#reactions-and-typing-indicators)
    - [Thread Meta](#thread-meta)
    - [Message History](#message-history)
    - [Channels](#channels)
    - [Direct Messages](#direct-messages)
    - [Capabilities](#capabilities)
    - [Mentioning Users](#mentioning-users)
- [Cards](#cards)
    - [Card Elements](#card-elements)
    - [Buttons and Actions](#buttons-and-actions)
    - [Action Callbacks](#action-callbacks)
    - [Raw Platform Payloads](#raw-platform-payloads)
- [Attachments](#attachments)
    - [Receiving Attachments](#receiving-attachments)
    - [Sending Attachments](#sending-attachments)
- [AI Agents](#ai-agents)
    - [Agent-Driven Bots](#agent-driven-bots)
    - [Conversation Memory](#conversation-memory)
    - [Agent Tools](#agent-tools)
    - [Tool Approvals](#tool-approvals)
    - [Steering](#steering)
    - [Scheduled Turns](#scheduled-turns)
- [Custom Drivers](#custom-drivers)
- [Testing](#testing)

## Introduction

Laravel Converse provides an expressive, unified API for building chat bots on Slack and Telegram. Converse normalizes each platform's webhooks into a small set of bot events, routes those events to your own handler classes, and gives you a single `Thread` object for replying, reacting, editing, and more — regardless of which platform the conversation lives on.

Converse also integrates with [Laravel AI](https://github.com/laravel/ai), allowing you to attach an AI agent to a bot in a single line. Converse manages the agent's conversation memory, streams platform typing indicators while the agent works, exposes thread-aware tools to the agent, and asks the user for approval before the agent runs sensitive tools.

Additional platforms may be added via Socialite-style [custom drivers](#custom-drivers).

## Installation

To get started, install Converse via the Composer package manager:

```shell
composer require laravel/converse
```

Next, you should publish and run the Converse migrations. Converse stores threads, message transcripts, and subscriptions in your database:

```shell
php artisan vendor:publish --tag=converse-migrations
php artisan migrate
```

Finally, you may publish the Converse configuration file and the `routes/bot.php` file where your bots are registered:

```shell
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-bots
```

## Configuration

Every chat platform your bots use is configured as a "connection" in the `connections` array of your application's `config/converse.php` configuration file. Each connection names a driver along with its own credentials, and a single platform may appear multiple times with different tokens:

```php
'connections' => [
    'slack' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_BOT_TOKEN'),
        'webhook_secret' => env('SLACK_WEBHOOK_SECRET'),
    ],

    'telegram' => [
        'driver' => 'telegram',
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],
],
```

### Slack

To connect a Slack workspace, create a Slack application and copy its bot token into the `SLACK_BOT_TOKEN` environment variable. Slack signs its webhooks with a signing secret it issues itself; copy the "Signing Secret" from your Slack application's **Basic Information** page into the `SLACK_WEBHOOK_SECRET` environment variable.

### Telegram

To connect a Telegram bot, create a bot with [@BotFather](https://t.me/botfather) and copy the token into the `TELEGRAM_BOT_TOKEN` environment variable. The `TELEGRAM_BOT_USERNAME` variable should contain your bot's username so Converse can detect mentions in group chats.

Telegram lets you choose your own webhook secret. You may generate one using the `converse:webhook-secret` Artisan command, which writes the secret to your environment file:

```shell
php artisan converse:webhook-secret telegram
```

### Webhooks

Converse registers a single webhook route for every bot and connection pair:

```text
https://your-app.test/converse/{bot}/{connection}
```

For example, a bot named `support` on the `telegram` connection receives its webhooks at `/converse/support/telegram`. You should register this URL with each platform: as the "Request URL" of your Slack application's event subscriptions and interactivity settings, or via Telegram's `setWebhook` API.

Webhook requests are verified and acknowledged immediately; the real work happens in a queued `HandleInboundEvent` job. You may choose the queue connection and queue name used for that work via the `queue` options in your `converse` configuration file. Nothing inbound is discarded — a message arriving while the bot is busy on the same thread is collected into the next turn.

## Defining Bots

Bots are registered in your application's `routes/bot.php` file using the `Converse` facade. A bot is given a name, a handler class, and the connections it listens on:

```php
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)
    ->connection('slack', 'telegram');
```

### Creating Handlers

To create a handler class, run the `make:bot` Artisan command:

```shell
php artisan make:bot SupportBot
```

The generated class lives in `app/Bots` and implements the `HandlesMentions` contract:

```php
namespace App\Bots;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;

class SupportBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user->name ?? 'there').'!');
    }
}
```

Handlers are resolved from the service container, so you may type-hint any dependencies your handler needs in its constructor.

### Handler Contracts

A handler opts into events by implementing one or more contracts from the `Laravel\Converse\Contracts` namespace. Each contract adds a single method to your handler:

| Contract | Method | Receives |
| --- | --- | --- |
| `HandlesMentions` | `handleMention` | Messages that mention the bot |
| `HandlesDirectMessages` | `handleDirectMessage` | Messages sent directly to the bot |
| `HandlesSubscribedMessages` | `handleSubscribedMessage` | Messages in [subscribed threads](#subscriptions) |
| `HandlesMessages` | `handleMessage` | Any message not matched above |
| `HandlesMessageUpdates` | `handleMessageUpdate` | Edited messages |
| `HandlesMessageDeletions` | `handleMessageDeleted` | Deleted messages |
| `HandlesCommands` | `handleCommand` | Slash commands |
| `HandlesActions` | `handleAction` | Button clicks and other interactions |
| `HandlesReactions` | `handleReaction` | Emoji reactions |
| `HandlesEvents` | `handle` | Every event without a dedicated handler |
| `HandlesFallback` | `handleFallback` | Events nothing else handled |

### Message Routing

An incoming message is routed to the first matching handler: direct messages reach `handleDirectMessage`, messages in subscribed threads reach `handleSubscribedMessage`, mentions reach `handleMention`, and everything else falls through to `handleMessage`. Messages sent by the bot itself are ignored.

Events with no matching handler are given to `handle` when the handler implements `HandlesEvents`, and finally to `handleFallback`.

### Subscriptions

Subscribing a thread routes every future message in that thread to your `handleSubscribedMessage` method, allowing a bot to follow a conversation after being mentioned once:

```php
public function handleMention(Message $message): void
{
    $message->thread()->subscribe();

    $message->thread()->send('I will follow this thread from now on.');
}
```

You may stop following a thread using the `unsubscribe` method, and check the current state using `isSubscribed`.

### Debouncing

Each thread's work is serialized: one turn runs at a time, and the newest message drives the turn. Messages that arrive while a turn is running ride along into the next turn via the message's `skipped` property:

```php
public function handleSubscribedMessage(Message $message): void
{
    $batch = [...$message->skipped, $message];

    // ...
}
```

You may also delay processing to collect rapid-fire messages into a single turn using the `debounce` method, which accepts a number of seconds:

```php
Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->debounce(3);
```

## Bot Events

### Messages

The `Laravel\Converse\BotEvents\Message` event describes an inbound message. It exposes the message text, the sending user, attachments, and edit metadata:

```php
public function handleDirectMessage(Message $message): void
{
    $message->text;
    $message->user->id;
    $message->user->name;
    $message->sentAt;
    $message->isMention;
    $message->isDirectMessage;
    $message->attachments;

    if ($message->isEdited()) {
        $message->editedAt;
    }
}
```

Every event provides a `thread` method returning the [`Thread`](#interacting-with-threads) the event belongs to.

### Commands

Slash commands reach the `handleCommand` method as a `Command` event. The `command` property contains the command name without its leading slash, while `text` contains everything typed after it:

```php
use Laravel\Converse\BotEvents\Command;

public function handleCommand(Command $command): void
{
    match ($command->command) {
        'ping' => $command->thread()->send('pong'),
        'help' => $command->thread()->send($this->help()),
        default => $command->thread()->send("Unknown command [/{$command->command}]."),
    };
}
```

### Actions

When a user clicks a [card button](#buttons-and-actions), your `handleAction` method receives an `Action` event carrying the button's action ID, its optional value, and the message the card was attached to:

```php
use Laravel\Converse\BotEvents\Action;

public function handleAction(Action $action): void
{
    match ($action->actionId) {
        'approve-refund' => $this->approve($action->value),
        'deny-refund' => $this->deny($action->value),
    };
}
```

### Reactions

Emoji reactions reach the `handleReaction` method as a `Reaction` event. The `added` property indicates whether the reaction was added or removed, and the `is` method compares emoji across platform formats:

```php
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\Emoji;

public function handleReaction(Reaction $reaction): void
{
    if ($reaction->is(Emoji::ThumbsUp) && $reaction->added) {
        $reaction->thread()->send('Glad you liked it!');
    }
}
```

## Interacting With Threads

The `Laravel\Converse\Thread` object is your handle on a conversation. Every bot event returns one via its `thread` method, and you may build one manually for outbound work:

```php
use Laravel\Converse\Facades\Converse;

$thread = Converse::bot('support')->thread('slack', 'C0123456789');
```

### Sending Messages

The `send` method delivers plain text, [Markdown](#sending-messages), or a [card](#cards) to the thread and returns a `SentMessage` instance:

```php
$sent = $thread->send('Deployment complete.');
```

To send formatted text, wrap standard Markdown in the `Markdown` value object. Each driver renders it using the platform's own formatting syntax:

```php
use Laravel\Converse\ValueObjects\Markdown;

$thread->send(Markdown::make('**Deployment complete** - see the [release notes](https://example.com).'));
```

### Editing and Deleting Messages

You may edit or delete a message the bot previously sent by passing its `SentMessage` instance to the `edit` and `delete` methods:

```php
$sent = $thread->send('Working on it...');

$thread->edit($sent, 'All done!');

$thread->delete($sent);
```

### Ephemeral Messages

The `sendEphemeral` method sends a message only the triggering user can see. On platforms without ephemeral messages, Converse falls back to a direct message automatically:

```php
$thread->sendEphemeral('Only you can see this.');
```

### Reactions and Typing Indicators

You may react to a sent message using the `react` method, which accepts a case of the `Emoji` enum or a raw emoji string. The `Emoji` enum translates each emoji into the format the platform expects:

```php
use Laravel\Converse\Enums\Emoji;

$thread->react($sent, Emoji::Rocket);
$thread->removeReaction($sent, Emoji::Rocket);
```

The `typing` method shows the platform's typing indicator while your bot prepares a reply:

```php
$thread->typing();
```

### Thread Meta

Threads carry a durable meta store, allowing your bot to remember state between turns:

```php
$thread->putMeta('step', 'awaiting-order-number');

$step = $thread->meta('step');
$all = $thread->meta();

$thread->forgetMeta('step');
```

### Message History

The `messages` method returns the thread's transcript, preferring the platform's own history when the driver supports it and falling back to the messages Converse has stored:

```php
foreach ($thread->messages(limit: 20) as $message) {
    // ...
}
```

The `users` method returns the human participants of the thread, and the `attachments` method returns every stored attachment across the transcript.

### Channels

The `channel` method returns a `Channel` object representing the thread's parent channel, allowing you to post at the channel root, read channel metadata, and keep channel-level meta isolated from thread meta:

```php
$channel = $thread->channel();

$channel->send('Posted outside the thread.');

$info = $channel->info();

$info?->name;
$info?->memberCount;
```

### Direct Messages

To open a direct message conversation with a user, invoke the `sendDirectMessage` method on the bot. It returns a `Thread` for the direct message conversation:

```php
Converse::bot('support')
    ->sendDirectMessage('slack', $userId)
    ->send('Your export is ready.');
```

### Capabilities

Not every platform supports every feature. Invoking an unsupported feature throws an `UnsupportedCapabilityException`; you may check first using the `supports` method with a case of the `Capability` enum:

```php
use Laravel\Converse\Enums\Capability;

if ($thread->supports(Capability::UpdateMessage)) {
    $thread->edit($sent, 'Updated.');
}
```

### Mentioning Users

The `mention` method renders a user mention in the platform's syntax, ready to embed in message text:

```php
$thread->send('Reviewed by '.$thread->mention($message->user));
```

## Cards

Cards are portable, structured messages. You compose a card once and each driver renders it natively — Slack receives Block Kit, Telegram receives formatted text with an inline keyboard:

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;

$thread->send(
    Card::make('Refund request')
        ->subtitle('Review required')
        ->children(
            Text::make('**Order #1042** - $49.00 on the _Pro_ plan'),
            Fields::make(
                Field::make('Customer', 'Jane Doe'),
                Field::make('Amount', '$49.00'),
            ),
            Actions::make(
                Button::make('approve-refund')->label('Approve')->value('1042')->primary(),
                Button::make('deny-refund')->label('Deny')->danger(),
            ),
        )
        ->fallback('Refund request for order #1042'),
);
```

The `fallback` method defines the plain text used for notifications and on surfaces that cannot render the card.

### Card Elements

Cards are composed from elements in the `Laravel\Converse\Cards` namespace:

| Element | Description |
| --- | --- |
| `Text` | A Markdown text block |
| `Image` | An image with optional alt text |
| `Fields` / `Field` | A grid of label / value pairs |
| `Table` | A table with headers, rows, and an optional caption |
| `Section` | A group of nested elements |
| `Divider` | A horizontal separator |
| `Actions` | A row of buttons and selects |
| `Button` | An interactive button |
| `LinkButton` | A button that opens a URL |
| `Select` / `RadioSelect` | A menu of options |

### Buttons and Actions

Each `Button` carries an action ID and an optional value. When clicked, the button dispatches an [`Action` event](#actions) to your handler. Buttons may be styled using the `primary` and `danger` methods, and the `once` method disables a button after its first click:

```php
Button::make('approve-refund')
    ->label('Approve')
    ->value('1042')
    ->once()
    ->primary();
```

### Action Callbacks

Instead of handling a button inside your bot, you may deliver the click to an external HTTP endpoint using the `callbackUrl` method. Converse dispatches a queued job that POSTs the action payload to the given URL:

```php
Button::make('approve-refund')
    ->label('Approve')
    ->callbackUrl('https://example.com/webhooks/refunds');
```

A button may open a URL or deliver a callback, but not both.

### Raw Platform Payloads

When a platform offers functionality the portable card elements do not cover, the `raw` method attaches a platform-native payload for a single driver. Every other platform renders the portable card:

```php
Card::make('Release notes')
    ->children(Text::make('Version 2.0 has shipped.'))
    ->raw('slack', ['blocks' => [
        ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Version 2.0* has shipped.']],
    ]]);
```

## Attachments

### Receiving Attachments

Files arriving on a message are downloaded once and staged on a filesystem disk before any handler runs. The message's `attachments` property contains an `Attachment` value object for each staged file:

```php
foreach ($message->attachments as $attachment) {
    $attachment->name;
    $attachment->mimeType;
    $attachment->contents();

    $attachment->store('exports/'.$attachment->name);
}
```

The staging disk, size limits, and MIME type allow-list are configured under the `attachments` key of your `converse` configuration file. Keep the staging disk private — these are files your users uploaded. Files outside the allow-list or over the size limit are not staged; they appear on the message's `unavailable` property instead so your bot can tell the user why.

### Sending Attachments

To send a file, build an `Attachment` from a storage disk, a local path, a URL, or raw contents, then pass it to the `sendAttachment` method with an optional caption:

```php
use Laravel\Converse\ValueObjects\Attachment;

$thread->sendAttachment(
    Attachment::fromStorage('reports/summary.pdf'),
    'This month\'s summary.',
);

$thread->sendAttachment(Attachment::fromContents($csv, 'export.csv', 'text/csv'));
```

## AI Agents

Converse integrates with [Laravel AI](https://github.com/laravel/ai) so a bot may be driven entirely by an AI agent. To get started, install the package:

```shell
composer require laravel/ai
```

### Agent-Driven Bots

Instead of writing handler methods, register an agent-driven bot using the `agent` method with any Laravel AI agent class:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');
```

The agent responds to mentions, direct messages, and messages in subscribed threads. While the agent works, Converse streams the platform's typing indicator, including the name of each tool the agent runs. You may have the bot automatically follow any thread it is mentioned in using the `subscribeMentions` method:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->subscribeMentions();
```

You may also resolve the agent per message using a closure, which receives the triggering `Message` and its `Thread`:

```php
Converse::agent('support', fn (Message $message) => $message->isDirectMessage
    ? new ConciergeAgent
    : new SupportAgent
)->connection('slack');
```

An agent-driven bot may still register one ordinary handler class via the `withHandler` method — useful for slash commands and button clicks alongside the agent.

### Conversation Memory

When the agent uses Laravel AI's `RemembersConversations` trait, Converse links each chat thread to one durable agent conversation. Follow-up messages in the same thread automatically continue that conversation, so the agent keeps its context across turns.

### Agent Tools

Agent-driven bots automatically expose a default set of thread-aware tools to the agent: reading message history, looking up users and channels, fetching attachments, adding reactions, and managing subscriptions. You may remove tools from the default set using the `withoutTools` method:

```php
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Ai\Tools\DeleteSubscription;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->withoutTools([CreateSubscription::class, DeleteSubscription::class]);
```

Any agent — including one attached to a different bot framework entirely — may pull Converse tools into its own `tools` method via the `Converse::tools` method. The toolset may be narrowed to a category, and tools resolve to nothing when no thread is in scope:

```php
use Laravel\Converse\Facades\Converse;

public function tools(): iterable
{
    return [
        ...Converse::tools()->threadContext(),
        ...Converse::tools()->reaction(),
    ];
}
```

### Tool Approvals

When the agent requests a tool marked as requiring approval, Converse pauses the run and sends the user a card with **Approve** and **Reject** buttons. The decision resumes the agent's conversation exactly where it stopped. You may mark tools as requiring approval using the toolset's `requireApproval` method within your agent's `tools` method:

```php
use Laravel\Converse\Ai\Tools\CreateMessage;
use Laravel\Converse\Facades\Converse;

public function tools(): iterable
{
    return Converse::tools()->messaging()->requireApproval(CreateMessage::class);
}
```

Tool approval requires an agent with durable conversation memory. Pending approvals expire after the `approval_ttl` configured in your `converse` configuration file.

### Steering

If a user sends another message while the agent is still responding, the in-flight run is interrupted and a new turn begins with the newest message. The superseded messages are not lost — they reach the agent through the new turn's context.

### Scheduled Turns

A bot may drive its own turns on a cron through the Laravel scheduler. Define a schedule on an agent-driven bot using the `schedule` method with a prompt, give it one or more destinations via the `in` method, and pick any Laravel scheduler frequency:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->schedule('Summarize yesterday and flag anything unusual.')
    ->in('slack', '#general')
    ->weekdays()->dailyAt('09:00');
```

Each fire enqueues a job on your queue, so scheduled turns require your scheduler and a queue worker to be running. Runs never overlap, and the schedule appears in `schedule:list` as `converse:{bot}:{name}`.

A schedule takes the agent's own name by default, so the one above is named `support`. The name identifies the schedule on your queue and in the commands below, and a bot that defines more than one schedule must name each of them:

```php
->schedule('Summarize yesterday and flag anything unusual.', 'digest')
```

The `in` method accepts a canonical channel identifier, a `#channel` name, or an `@username`, and may be called once per destination — every destination receives its own agent turn. Names resolve through the platform once and the answer is cached for a day. An `@username` destination opens a direct message with that person:

```php
->schedule('Nudge for a status update.', 'nudge')
    ->in('slack', '#incidents')
    ->in('slack', 'C0123ABC')
    ->in('slack', '@nuno')
```

Every scheduled turn starts a new top-level message rather than landing inside an existing thread.

On Slack, `#channel` names resolve through the channels the bot may list, and `@username` lookups require the `users:read` scope. On Telegram, a public group resolves from its `#name`, while private groups and direct messages must be addressed by chat id — Telegram only reveals a chat id once the bot has seen the chat, at which point it is stored on the `converse_threads` table.

The agent is told that a schedule started the turn and nobody is waiting on an answer, so a conditional prompt — "report only if something needs attention" — sends nothing when there is nothing to report.

An agent-driven bot also answers replies in any thread its own message started, whether that message came from a schedule or from `send`, without needing a mention or a subscription. A scheduled report therefore becomes a conversation as soon as somebody replies under it. Since a scheduled turn belongs to no one, anyone in the thread may answer its tool approval prompts.

Two commands help while developing: `converse:schedules` lists every registered schedule with its destinations and next due date, and `converse:schedule {bot} {name}` fires one immediately.

## Custom Drivers

Additional platforms may be registered Socialite-style using the `extend` method, typically within the `boot` method of a service provider. The callback receives the connection's configuration array and returns an implementation of `Laravel\Converse\Contracts\Drivers\Driver`:

```php
use Laravel\Converse\Facades\Converse;

Converse::extend('discord', fn (array $config) => new DiscordDriver($config));
```

Then, reference the driver from a connection in your `converse` configuration file:

```php
'connections' => [
    'discord' => [
        'driver' => 'discord',
        'bot_token' => env('DISCORD_BOT_TOKEN'),
    ],
],
```

A driver implements only the capabilities its platform offers by adding interfaces from the `Laravel\Converse\Contracts\Drivers` namespace, such as `SupportsUpdateMessages` or `SupportsCreateReactions`. The [`supports`](#capabilities) method and the agent toolset respect these interfaces automatically.

## Testing

The `Converse::fake` method swaps every connection for a fake driver that records outbound activity, allowing you to exercise a bot without contacting any platform. Inbound events may be pushed through the full routing pipeline using the `incoming` method:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

test('the bot replies to a mention', function () {
    $fake = Converse::fake();

    Converse::incoming('support', new Message(
        threadId: new ThreadId('slack', 'C0123456789'),
        text: 'Hello @support',
        user: new User('U0000001', name: 'Jane'),
        sentAt: new DateTimeImmutable,
        isMention: true,
    ));

    $fake->assertSent('Hello, Jane!');
});
```

The fake provides several convenient assertion methods:

```php
$fake->assertSent('Deployment complete.');
$fake->assertSent(fn ($content, $threadId) => $threadId->channel === 'C0123456789');
$fake->assertNothingSent();
$fake->assertAttachmentSent('export.csv');
$fake->assertDirectMessageSent('slack', 'U0000001', 'Your export is ready.');
```

Sent messages, edits, deletions, reactions, and typing indicator calls are also available for direct inspection via the fake's public `sent`, `edited`, `deleted`, `reactions`, and `typings` properties.
