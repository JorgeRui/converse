<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Traits\Macroable;
use Laravel\Converse\Ai\StreamAdapter;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsTemplates;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Contracts\Drivers\SupportsUserLookup;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;
use RuntimeException;

class Thread
{
    use Macroable;

    public function __construct(
        public ThreadId $threadId,
        protected Driver $driver,
        protected ConversationStore $conversations,
        public ?User $user = null,
        protected bool $directMessage = false,
        protected ?string $bot = null,
        protected ?string $messageId = null,
    ) {}

    public function connection(): string
    {
        return $this->threadId->connection;
    }

    public function platform(): string
    {
        return $this->driver->platform();
    }

    public function isDirectMessage(): bool
    {
        return $this->directMessage;
    }

    public function supports(Capability $capability): bool
    {
        return $capability->supportedBy($this->driver);
    }

    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver
     */
    protected function driverFor(string $contract, Capability ...$capabilities): Driver
    {
        if (! $this->driver instanceof $contract) {
            throw $this->unsupported(...$capabilities);
        }

        return $this->driver;
    }

    protected function unsupported(Capability ...$capabilities): RuntimeException
    {
        return new RuntimeException(sprintf(
            'The [%s] connection does not support %s.',
            $this->threadId->connection,
            implode(' or ', array_map(fn (Capability $capability): string => $capability->label(), $capabilities)),
        ));
    }

    public function send(Card|Markdown|string $content): SentMessage
    {
        return $this->deliver($this->threadId, $content);
    }

    protected function deliver(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return $this->record($this->driver->send($threadId, $content), $content);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function record(SentMessage $sent, Card|Markdown|string $content, array $meta = []): SentMessage
    {
        $this->conversations->storeBotMessage($this->bot, $sent, $this->textFor($content), $meta);

        return $sent;
    }

    protected function textFor(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? $content->fallbackText() : (string) $content;
    }

    public function sendEphemeral(Card|Markdown|string $content): SentMessage
    {
        if ($this->user instanceof User && $this->driver instanceof SupportsEphemeralMessages) {
            return $this->driver->sendEphemeral($this->threadId, $content, $this->user);
        }

        if ($this->directMessage) {
            return $this->send($content);
        }

        if (! $this->user instanceof User) {
            throw new RuntimeException('Unable to send an ephemeral message without a recipient.');
        }

        $directMessage = $this
            ->driverFor(SupportsDirectMessages::class, Capability::CreateEphemeralMessage, Capability::CreateDirectMessage)
            ->openDirectMessage($this->user->id);

        return $this->record($this->driver->send(
            new ThreadId($this->threadId->connection, $directMessage->channel, $directMessage->thread),
            $content,
        ), $content);
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        $edited = $this->driverFor(SupportsMessageEditing::class, Capability::UpdateMessage)
            ->edit($message, $content);

        $this->conversations->updateBotMessage($this->bot, $message, $this->textFor($content));

        return $edited;
    }

    public function delete(SentMessage $message): void
    {
        $this->driverFor(SupportsMessageDeletion::class, Capability::DeleteMessage)->delete($message);

        $this->conversations->deleteBotMessage($this->bot, $message);
    }

    public function stream(mixed $stream): SentMessage
    {
        $text = '';

        $deltas = (function () use ($stream, &$text): Generator {
            foreach (StreamAdapter::deltas($stream) as $delta) {
                $text .= $delta;

                yield $delta;
            }
        })();

        $sent = $this->driver->stream($this->threadId, $deltas);

        return $this->record($sent, $text);
    }

    public function subscribe(): void
    {
        $this->conversations->subscribe($this->threadId, $this->bot);
    }

    public function unsubscribe(): void
    {
        $this->conversations->unsubscribe($this->threadId, $this->bot);
    }

    public function isSubscribed(): bool
    {
        return $this->conversations->isSubscribed($this->threadId, $this->bot);
    }

    public function meta(?string $name = null, mixed $default = null): mixed
    {
        return Arr::get($this->conversations->meta($this->threadId, $this->bot), $name, $default);
    }

    public function putMeta(string $name, mixed $value): void
    {
        $this->conversations->putMeta($this->threadId, $name, $value, $this->bot);
    }

    public function forgetMeta(string $name): void
    {
        $this->conversations->forgetMeta($this->threadId, $name, $this->bot);
    }

    public function typing(?string $status = null): void
    {
        if ($this->driver instanceof SupportsTyping) {
            $driver = $this->driver;

            rescue(function () use ($driver, $status): void {
                $driver->typing($this->threadId, $this->messageId, $status);
            });
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplate(string $name, string $language, array $components = []): SentMessage
    {
        $sent = $this->driverFor(SupportsTemplates::class, Capability::CreateTemplateMessage)
            ->sendTemplate($this->threadId, $name, $language, $components);

        return $this->record($sent, $name, [
            'template' => ['name' => $name, 'language' => $language, 'components' => $components],
        ]);
    }

    public function markAsRead(string $messageId): void
    {
        $this->driverFor(SupportsReadReceipts::class, Capability::CreateReadReceipt)->markAsRead($messageId);
    }

    public function react(SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor(SupportsReactions::class, Capability::CreateReaction)->react($message, $emoji);
    }

    public function removeReaction(SentMessage $message, Emoji|string $emoji): void
    {
        $this->driverFor(SupportsReactions::class, Capability::DeleteReaction)->removeReaction($message, $emoji);
    }

    /**
     * @return iterable<int, Message>
     */
    public function messages(): iterable
    {
        return $this->history();
    }

    /**
     * @return iterable<int, Message>
     */
    public function allMessages(): iterable
    {
        return $this->history(oldestFirst: true);
    }

    /**
     * @return iterable<int, Message>
     */
    protected function history(bool $oldestFirst = false): iterable
    {
        if (! $this->driver instanceof SupportsHistory) {
            return $this->conversations->messages($this->threadId, $this->bot, $oldestFirst);
        }

        $driver = $this->driver;

        return LazyCollection::make(function () use ($driver, $oldestFirst): Generator {
            $delivered = false;

            foreach ($oldestFirst ? $driver->allMessages($this->threadId) : $driver->messages($this->threadId) as $message) {
                $delivered = true;

                yield $message;
            }

            if (! $delivered) {
                yield from $this->conversations->messages($this->threadId, $this->bot, $oldestFirst);
            }
        })->remember();
    }

    /**
     * @return array<int, User>
     */
    public function users(): array
    {
        $users = [];

        foreach ($this->allMessages() as $message) {
            if (! $message->user->isBot && $message->user->id !== '') {
                $users[$message->user->id] ??= $message->user;
            }
        }

        return array_values($users);
    }

    public function channel(): Channel
    {
        return new Channel(
            $this->threadId->channelId(),
            $this->driver,
            $this->conversations,
            $this->user,
            $this->directMessage,
            $this->bot,
        );
    }

    public function mention(User|string $user): string
    {
        return $this->driver->mention($user);
    }

    public function userInfo(User|string $user): ?User
    {
        $id = $user instanceof User ? $user->id : $user;

        if ($id === '' || ! $this->driver instanceof SupportsUserLookup) {
            return null;
        }

        return $this->driver->userInfo($id);
    }
}
