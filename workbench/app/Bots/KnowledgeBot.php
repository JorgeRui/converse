<?php

declare(strict_types=1);

namespace Workbench\App\Bots;

use BadMethodCallException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Action;
use Laravel\Converse\Attachment;
use Laravel\Converse\AttachmentType;
use Laravel\Converse\Attributes\Debounce;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Emoji;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;
use RuntimeException;
use Workbench\App\Ai\KnowledgeAgent;
use Workbench\App\Notifications\DemoNotification;

#[Debounce(1500)]
final class KnowledgeBot implements HandlesActions, HandlesCommands, HandlesDirectMessages, HandlesFallback, HandlesMentions, HandlesMessages, HandlesReactions, HandlesSubscribedMessages
{
    public function handleCommand(Command $command): void
    {
        $thread = $command->thread();

        match ($command->command) {
            'start', 'help' => $thread->send($this->help()),
            'ping' => $thread->send('pong'),
            'docs' => $this->docs($command),
            'card' => $this->card($thread),
            'raw' => $this->rawCard($thread),
            'markdown' => $this->markdown($thread),
            'lifecycle' => $this->lifecycle($thread),
            'emoji' => $this->emoji($thread),
            'state' => $this->state($thread),
            'subscribe' => $this->subscribe($thread),
            'unsubscribe' => $this->unsubscribe($thread),
            'typing' => $this->typing($thread),
            'whoami' => $this->whoami($command),
            'channel' => $this->channel($thread),
            'history' => $this->history($thread),
            'attach' => $this->attach($thread),
            'ephemeral' => $thread->sendEphemeral('Only you can see this. Telegram falls back to a direct message.'),
            'dm' => $this->directMessage($command),
            'notify' => $this->notify($command),
            'stream' => $thread->stream($this->deltas()),
            'event' => $this->event($command),
            default => $thread->send("Unknown command [/{$command->command}]. Try /help."),
        };
    }

    public function handleAction(Action $action): void
    {
        $thread = $action->thread();

        match ($action->actionId) {
            'demo-approve' => $thread->send("Approved. The button carried the value [{$action->value}], and the card was message [{$action->messageId}]."),
            'demo-deny' => $thread->send('Denied. Buttons may omit a value entirely.'),
            default => $thread->send("Unhandled action [{$action->actionId}]."),
        };
    }

    public function handleReaction(Reaction $reaction): void
    {
        $description = $reaction->added ? 'added' : 'removed';

        $reaction->thread()->send($reaction->is(Emoji::ThumbsUp)
            ? "You {$description} a thumbs up, matched across platform emoji formats."
            : "You {$description} [{$reaction->emoji}] on message [{$reaction->messageId}].");
    }

    public function handleMention(Message $message): void
    {
        $thread = $message->thread();

        $thread->subscribe();

        $thread->send("You mentioned me, so this thread is now subscribed. Say anything to continue, or send /unsubscribe.\n\nYou said: {$message->text}");
    }

    public function handleSubscribedMessage(Message $message): void
    {
        $message->thread()->send($this->describeBatch($message, 'subscribed thread'));
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send($this->describeBatch($message, 'direct message'));
    }

    public function handleMessage(Message $message): void
    {
        if (! str_starts_with(mb_strtolower($message->text), 'converse')) {
            return;
        }

        $message->thread()->send('Unsubscribed threads only reach this handler when the text matches. Send /help for the full demo.');
    }

    public function handleFallback(BotEvent $event): void
    {
        $event->thread()->send('That event had no matching handler. Try /help.');
    }

    protected function help(): string
    {
        return implode("\n", [
            'KnowledgeBot answers Laravel documentation questions. Every command below exercises a documented Converse feature.',
            '',
            '/docs <query> - Search the Laravel ecosystem documentation over MCP',
            '/ping - Confirm the bot is online',
            '/card - Portable card with a subtitle, image, fields, and buttons',
            '/raw - Card carrying a raw Slack payload with a portable fallback',
            '/markdown - Standard Markdown through each platform renderer',
            '/lifecycle - Send, react, edit, then delete one message',
            '/emoji - React using the Emoji enum and a custom shortcode',
            '/state - Write, read, and forget thread state',
            '/subscribe - Route later messages to the subscribed handler',
            '/unsubscribe - Stop routing them',
            '/typing - Show the platform typing indicator',
            '/whoami - Author fields, mention syntax, and the resolved user',
            '/channel - Channel info, channel state, and a channel-root post',
            '/history - Thread history and participants',
            '/attach - Send a generated file attachment',
            '/ephemeral - Ephemeral reply, or a direct message fallback',
            '/dm - Open a direct message with you',
            '/notify - Deliver a Laravel notification through Converse',
            '/stream - Stream a reply, edited in place',
            '/event - Dump the normalized event object',
        ]);
    }

    protected function docs(Command $command): void
    {
        $thread = $command->thread();
        $query = trim($command->text);

        if ($query === '') {
            $thread->send('Search the Laravel documentation with `/docs queue retries`.');

            return;
        }

        $thread->typing();

        $result = KnowledgeAgent::docs()->callTool(KnowledgeAgent::DOCS_TOOL, [
            'queries' => [$query],
            'token_limit' => 1500,
        ]);

        $thread->send(Markdown::make(mb_substr($result->text(), 0, 3500)));
    }

    protected function card(Thread $thread): void
    {
        $thread->send(
            Card::make('Refund request')
                ->subtitle('Review required')
                ->image('https://laravel.com/img/logomark.min.svg', 'Laravel logomark')
                ->text('**Order #1042** - $49.00 on the _Pro_ plan')
                ->fields([
                    'Customer' => 'Jane Doe',
                    'Connection' => $thread->connection(),
                    'Platform' => $thread->platform(),
                ])
                ->actions(
                    Button::make('demo-approve')->label('Approve')->value('1042')->primary(),
                    Button::make('demo-deny')->label('Deny')->danger(),
                )
                ->fallback('Refund request for order #1042'),
        );
    }

    protected function rawCard(Thread $thread): void
    {
        $thread->send(
            Card::make('Raw payload')
                ->text('Slack receives a raw Block Kit payload. Every other platform renders this portable card.')
                ->fallback('Raw payload demo')
                ->raw('slack', ['blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Raw Block Kit* bypasses portable rendering.']],
                ]]),
        );
    }

    protected function markdown(Thread $thread): void
    {
        $thread->send(Markdown::make(
            "**Deployment complete**\n\nSee the [release notes](https://github.com/laravel/converse/releases).\n\n- `composer test` passed\n- _No migrations required_",
        ));
    }

    protected function lifecycle(Thread $thread): void
    {
        $sent = $thread->send('Working on it...');

        if ($thread->supportsReactions()) {
            $thread->react($sent, Emoji::Eyes);
        }

        $thread->edit($sent, 'All done! Deleting this message next.');

        $thread->delete($sent);

        $thread->send("That message was sent, reacted to, edited, and deleted. Its platform id was [{$sent->id}].");
    }

    protected function emoji(Thread $thread): void
    {
        if (! $thread->supportsReactions()) {
            $thread->send('This platform does not accept reactions.');

            return;
        }

        $sent = $thread->send('React target. Add a thumbs up to trigger the reaction handler.');

        $thread->react($sent, Emoji::Rocket);
        $thread->react($sent, ':unicorn_face:');

        $thread->send(sprintf(
            'Slack sees [%s] and Telegram and Discord see [%s].',
            Emoji::Rocket->shortcodes()[0],
            Emoji::Rocket->value,
        ));

        $thread->removeReaction($sent, Emoji::Rocket);
    }

    protected function state(Thread $thread): void
    {
        $thread->putState('step', 'awaiting-order-number');
        $thread->putState('attempts', ((int) $thread->state('attempts', 0)) + 1);

        $thread->send(sprintf(
            "step: %s\nattempts: %d\nall state: %s",
            (string) $thread->state('step'),
            (int) $thread->state('attempts'),
            json_encode($thread->state()),
        ));

        $thread->forgetState('step');

        $thread->send('Forgot [step]. The attempt counter survives until the cache entry expires.');
    }

    protected function subscribe(Thread $thread): void
    {
        $thread->subscribe();

        $thread->send('Subscribed. Every message here now reaches the subscribed handler.');
    }

    protected function unsubscribe(Thread $thread): void
    {
        $thread->unsubscribe();

        $thread->send(sprintf('Unsubscribed. isSubscribed() now reports [%s].', $thread->isSubscribed() ? 'true' : 'false'));
    }

    protected function typing(Thread $thread): void
    {
        $thread->typing();

        $thread->send('The typing indicator ran until this message arrived.');
    }

    protected function whoami(Command $command): void
    {
        $thread = $command->thread();
        $author = $command->author;
        $user = $command->user();

        $thread->send(implode("\n", [
            'id: '.$author->id,
            'name: '.($author->name ?? 'unknown'),
            'username: '.($author->username ?? 'unknown'),
            'email: '.($author->email ?? 'unknown'),
            'isBot: '.($author->isBot ? 'true' : 'false'),
            'isCurrentBot: '.($author->isCurrentBot ? 'true' : 'false'),
            'mention: '.$thread->mention($author),
            'resolved user: '.($user?->getAuthIdentifier() ?? 'none, set CONVERSE_DEMO_RESOLVE_USERS=true'),
            'direct message: '.($thread->isDirectMessage() ? 'true' : 'false'),
        ]));
    }

    protected function channel(Thread $thread): void
    {
        $channel = $thread->channel();

        $channel->putState('last-command', 'channel');

        $info = $channel->info();

        $channel->send(implode("\n", [
            'Posted at the channel root, outside this thread.',
            'channel id: '.$channel->channelId->channel,
            'name: '.($info?->name ?? 'unavailable'),
            'members: '.($info?->memberCount ?? 'unavailable'),
            'direct message: '.($info?->isDirectMessage ? 'true' : 'false'),
            'channel state is isolated from thread state: '.json_encode($channel->state()),
        ]));
    }

    protected function history(Thread $thread): void
    {
        try {
            $recent = LazyCollection::make($thread->messages())->take(5)->map(
                fn (Message $message): string => "- {$message->author->id}: {$message->text}",
            )->implode("\n");

            $participants = collect($thread->participants())->pluck('id')->implode(', ');

            $thread->send("Five most recent messages:\n{$recent}\n\nParticipants: {$participants}");
        } catch (BadMethodCallException $e) {
            $thread->send("This platform exposes no history API: {$e->getMessage()}");
        }
    }

    protected function attach(Thread $thread): void
    {
        $thread->send('Here is a generated report.', [
            Attachment::fromContent("Converse demo report\nGenerated for {$thread->platform()}.\n", 'report.txt', 'text/plain'),
            Attachment::fromUrl('https://laravel.com/img/logomark.min.svg', 'logomark.svg')->as(AttachmentType::Image),
        ]);
    }

    protected function directMessage(Command $command): void
    {
        try {
            Converse::bot('knowledge')
                ->sendDirectMessage($command->threadId->connection, $command->author)
                ->send('This arrived as a direct message opened from your author record.');
        } catch (RuntimeException $e) {
            $command->thread()->send("Could not open a direct message: {$e->getMessage()}");
        }
    }

    protected function notify(Command $command): void
    {
        Notification::route('converse', $command->threadId)
            ->notify(new DemoNotification('Delivered through the Converse notification channel.'));
    }

    protected function event(Command $command): void
    {
        $command->thread()->send(sprintf(
            "command: %s\ntext: %s\nid: %s\nthreadId: %s\nrestored: %s",
            $command->command,
            $command->text === '' ? '(none)' : $command->text,
            $command->id ?? 'none',
            (string) $command->threadId,
            (string) ThreadId::decode((string) $command->threadId),
        ));
    }

    /**
     * @return iterable<int, string>
     */
    protected function deltas(): iterable
    {
        foreach (['Streaming ', 'a reply ', 'one delta ', 'at a time. ', 'Converse edits ', 'the placeholder ', 'in place.'] as $delta) {
            yield $delta;
        }
    }

    protected function describeBatch(Message $message, string $route): string
    {
        $batch = [...$message->skipped, $message];

        $lines = [
            "Routed through the {$route} handler.",
            'text: '.$message->text,
            'attachments: '.count($message->attachments),
            'edited: '.($message->isEdited() ? 'yes, at '.$message->editedAt?->format('c') : 'no'),
        ];

        if (count($batch) > 1) {
            $lines[] = sprintf('Debounced %d messages into this turn: %s', count($batch), collect($batch)->pluck('text')->implode(' | '));
        }

        return implode("\n", $lines);
    }
}
