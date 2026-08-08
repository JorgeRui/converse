<p align="center"><img src="/art/logo.svg" alt="Logo Laravel Converse"></p>

<p align="center">
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/dt/laravel/converse" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/v/laravel/converse" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/converse"><img src="https://img.shields.io/packagist/l/laravel/converse" alt="License"></a>
</p>

## Introduction

Laravel Converse provides an expressive, fluent interface for connecting Laravel applications to Slack, Telegram, and Discord. Incoming platform events are normalized into consistent message, action, reaction, and command objects, while outgoing messages may use portable cards that are rendered for each platform.

Converse optionally integrates with the [Laravel AI SDK](https://github.com/laravel/ai), allowing an AI agent to respond to direct messages, mentions, and subscribed threads. Custom platform drivers may be registered using a Socialite-style extension API.

All Converse state, including subscriptions, thread state, locks, deduplication markers, and Telegram history, is stored in a configurable cache store. Webhook requests are verified and acknowledged immediately, while event processing is performed by your application's queue workers.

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

Once your platform credentials have been configured, you may define your application's bots in the `routes/bots.php` file.

## Defining Bots

The `agent` method may be used to connect a bot to a Laravel AI agent. Agents and agent tools require the [Laravel AI SDK](https://github.com/laravel/ai), which you may install separately:

```bash
composer require laravel/ai
```

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->agent(SupportAgent::class);
```

Direct messages will invoke the agent automatically. Mentions will invoke the agent and subscribe the thread, allowing subsequent messages in the same thread to continue invoking it. A fresh agent instance is resolved for each event. Explicit message handlers take precedence over the agent fallback.

### Defining Bots Without Agents

Converse may also be used without an AI agent. Closures and invokable classes may be registered to handle incoming events directly:

```php
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\Thread;

Converse::bot('support')
    ->connection('slack', 'telegram', 'discord')
    ->onDirectMessage(function (Message $message, Thread $thread): void {
        $thread->post('Hello! Mention me in a channel or use /status.');
    })
    ->onMention(function (Message $message, Thread $thread): void {
        $thread->subscribe();

        $thread->post(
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
        $thread->postEphemeral('This thread is no longer subscribed.');
    })
    ->onReaction([Emoji::ThumbsUp, Emoji::ThumbsDown], function (Reaction $reaction, Thread $thread): void {
        $thread->putState('last_feedback', $reaction->emoji);
    })
    ->onCommand('/status', function (Command $command, Thread $thread): void {
        $thread->postEphemeral('All support systems are operational.');
    })
    ->fallback(function (Message|Action|Reaction|Command $event, Thread $thread): void {
        $thread->postEphemeral('I could not handle that request.');
    });
```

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

Handlers receive the event first and the active `Thread` second. The `fallback` handler receives messages, actions, reactions, and commands that were not handled by an explicit handler or agent. The example demonstrates every routing hook, portable cards, subscriptions, ephemeral messages, and thread state. A thread must be subscribed before subsequent messages are passed to an `onSubscribedMessage` handler.

Class handlers are normal invokable application classes. Laravel resolves them from the container, so dependencies may be type-hinted in the constructor:

```php
namespace App\Converse;

use Laravel\Converse\Message;
use Laravel\Converse\Thread;

final class ContinueSupportConversation
{
    public function __invoke(Message $message, Thread $thread): void
    {
        $thread->post("We received: {$message->text}");
    }
}
```

The `connection` method accepts one or more configured connection names. The built-in connections are named `slack`, `telegram`, and `discord` by default.

Each bot receives webhooks at `POST /converse/{bot}`. Requests are verified using the platform's signing mechanism, acknowledged immediately, and processed on your queue. Events within the same thread are serialized using a configurable cache lock, and deduplication is recorded after processing succeeds.

### Controlling Overlapping Messages

By default, messages that arrive while a handler is running are queued. Once the current handler finishes, Converse invokes the handler with the latest queued message and provides the earlier messages through an optional `MessageContext` argument:

```php
use Laravel\Converse\Concurrency\MessageContext;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

Converse::bot('support')
    ->connection('telegram')
    ->concurrency('queue')
    ->onDirectMessage(function (Message $message, Thread $thread, MessageContext $context): void {
        $messages = [...$context->skipped, $message];
        $thread->post(collect($messages)->pluck('text')->implode("\n\n"));
    });
```

The `burst` strategy also waits before processing the first message. Messages received during that window are grouped into one turn, which is useful when users send several short messages in succession:

```php
Converse::bot('support')->concurrency([
    'strategy' => 'burst',
    'debounce' => 1500,
]);
```

The `debounce` value is expressed in milliseconds. Both strategies serialize handler and agent execution using the thread's cache lock. Actions, reactions, and commands are always processed individually. Agents receive the skipped and latest message text as one prompt, separated by blank lines.

Application-wide defaults are configured under `processing.concurrency`:

```php
'processing' => [
    'concurrency' => [
        'strategy' => env('CONVERSE_CONCURRENCY', 'queue'),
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

When a bot uses multiple connections for the same platform, each connection should use an explicit webhook URL such as `/converse/support/slack` or `/converse/support/slack-hr`.

### Using Multiple Platforms

A bot may serve several platforms while sharing the same handlers. The `connection` method accepts one or more configured connection names:

```php
Converse::bot('support')->connection('slack', 'telegram', 'discord');

Converse::bot('sales')->connection(['slack', 'telegram']);
```

Different platforms may post to the same `/converse/{bot}` URL. Converse identifies Slack and Discord requests using their signature headers and Telegram requests using their update payload before asking the matching connection to authenticate the request. Requests that do not match a configured connection receive a `404` response.

Custom drivers may identify their platform by overriding the `handles` method. Connections that cannot identify their platform from the request should use an explicit `/converse/{bot}/{connection}` webhook URL.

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

$thread->post(
    Card::make('Refund request')
        ->text('**Order #1042** - $49.00')
        ->fields(['Customer' => 'Jane', 'Plan' => 'Pro'])
        ->actions(
            Button::make('approve-refund')->label('Approve')->value($order->id)->primary(),
            Button::make('deny-refund')->label('Deny')->danger(),
        )
        ->fallback('Refund request for order #1042'),
);
```

When the portable set is not enough, bypass the renderer for one platform: `Card::make()->raw('slack', ['blocks' => [...]])`.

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

$thread->post('Here is the report.', [
    Attachment::fromStorage('reports/annual.pdf'),
    Attachment::fromStorage('reports/annual.pdf', disk: 's3'),
    Attachment::fromPath(storage_path('report.pdf')),
    Attachment::fromContent($pdf, 'report.pdf', 'application/pdf'),
    Attachment::fromUrl('https://example.com/report.pdf'),
]);
```

The type is inferred from the file name so each platform picks its own upload endpoint. Override it when the name is not enough:

```php
Attachment::fromStorage('voice.bin')->asAudio();
Attachment::fromStorage('clip.bin')->asVideo();
Attachment::fromStorage('diagram.bin')->asImage();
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

## Streaming Responses

The thread's `stream` method accepts a Laravel AI streamed response, an iterable of text deltas, or a string. Converse posts a placeholder message and edits it at the interval configured by `converse.streaming.interval`, repairing incomplete Markdown while the response is being generated.

Slack's native streaming API is used when available. Other drivers fall back to throttled message edits.

## Integrating Laravel AI

Converse provides a transport integration for Laravel AI agents. The agent remains responsible for its instructions, model, memory, and tools, while Converse manages platform routing, conversation mapping, response streaming, and tool approvals.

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

When an agent is assigned to a bot, Converse uses the following routing conventions:

- Direct messages invoke the agent.
- Mentions invoke the agent and subscribe the thread.
- Messages in subscribed threads invoke the agent.
- Explicit `onDirectMessage()`, `onMention()`, and `onSubscribedMessage()` handlers override the agent for that route.
- Each event resolves a fresh agent instance from Laravel's container.
- `subscribe: false` disables automatic mention subscriptions.

Converse consumes the complete Laravel AI stream. Text deltas are relayed to the platform, non-text events remain available on the completed response, and stream errors propagate so the queued job may be retried.

### Identifying Users

You may define how platform authors are mapped to your application's users in a service provider:

```php
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;

Converse::identifyUsing(function (Author $author, string $driver) {
    return User::where("{$driver}_user_id", $author->id)->first();
});
```

The message and thread `user` methods will then return the resolved user. For agents that implement Laravel AI's `RemembersConversations` contract, Converse starts the AI conversation when the first message is received and continues that conversation for subsequent messages in the same platform thread. Unidentified authors are handled without durable AI memory.

If an agent requires tenant-specific construction, you may provide a closure instead of a class name:

```php
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

Converse::bot('support')
    ->connection('slack')
    ->agent(
        fn (Message $message, Thread $thread): Agent =>
            SupportAgent::make(account: $message->user()?->account),
    );
```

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
    request_url: https://example.com/converse/support
    bot_events: [app_mention, message.im, message.channels, reaction_added]
  interactivity:
    is_enabled: true
    request_url: https://example.com/converse/support
oauth_config:
  scopes:
    bot: [app_mentions:read, chat:write, channels:history, im:history, reactions:read, reactions:write, commands]
```

After creating the application, set the `SLACK_BOT_TOKEN` and `SLACK_SIGNING_SECRET` environment variables.

### Telegram

After creating a bot using [@BotFather](https://t.me/BotFather), set the `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, and `TELEGRAM_WEBHOOK_SECRET_TOKEN` environment variables. You may then register the Converse webhook with Telegram:

```bash
curl "https://api.telegram.org/bot$TELEGRAM_BOT_TOKEN/setWebhook" \
    -d "url=https://example.com/converse/support" \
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

The application's Interactions Endpoint URL should point to your bot's Converse webhook, such as `https://example.com/converse/support`. Converse defers Discord interactions within Discord's three-second response window and processes them on your queue.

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
        $thread->post("Hello, {$message->text}!");
    });

Converse::incoming('support', new Message(
    threadId: new ThreadId('slack', 'C123'),
    text: 'Taylor',
    author: new Author('U1'),
    isDirectMessage: true,
));

$fake->assertSent('Hello, Taylor!');
```

The fake also provides `assertStreamed` and `assertNothingSent` methods.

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
| `SupportsInlineResponses` | `respond()` | A `204 No Content` webhook response |
| `SupportsPolling` | `updates()` | `converse:poll` reports the bot cannot be polled |

The `handles` method may be overridden when the platform can be identified from the incoming request. This allows bots serving several different platforms to share one webhook URL.

Slack implements `SupportsTyping` through its AI assistant status API. Calling `$thread->typing()` in a Slack thread displays "is thinking..." until the bot replies. Telegram and Discord display their native typing indicators.

## Contributing

Thank you for considering contributing to Converse! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/converse/security/policy) on how to report security vulnerabilities.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
