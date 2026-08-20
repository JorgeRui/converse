<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Command;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Message;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageType;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\Models\AgentConversation;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use RuntimeException;
use Throwable;

class DatabaseConversationStore implements ConversationStore
{
    public function __construct(
        protected ThreadCoordinator $coordinator,
        protected BotRegistrar $bots,
        protected FilesystemFactory $filesystem,
    ) {}

    public function subscribe(ThreadId $threadId, ?string $bot = null): void
    {
        $this->threadRow($threadId, $bot, create: true)->forceFill(['subscribed_at' => Date::now()])->save();
    }

    public function unsubscribe(ThreadId $threadId, ?string $bot = null): void
    {
        $this->threadRow($threadId, $bot)?->forceFill(['subscribed_at' => null])->save();

        if ($bot !== null) {
            $this->threadRow($threadId, null)?->forceFill(['subscribed_at' => null])->save();
        }
    }

    public function isSubscribed(ThreadId $threadId, ?string $bot = null): bool
    {
        if ($this->threadRow($threadId, $bot)?->subscribed_at !== null) {
            return true;
        }

        return $bot !== null
            && $this->threadRow($threadId, null)?->subscribed_at !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function state(ThreadId $threadId, ?string $bot = null): array
    {
        $state = $this->threadRow($threadId, $bot)?->state;

        if ($bot !== null && $state === null) {
            $state = $this->threadRow($threadId, null)?->state;
        }

        return is_array($state) ? $state : [];
    }

    public function putState(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void
    {
        $this->coordinator->withStateLock($threadId, $bot, function () use ($threadId, $name, $value, $bot): void {
            $state = $this->state($threadId, $bot);

            $state[$name] = $value;

            $this->threadRow($threadId, $bot, create: true)->forceFill(['state' => $state])->save();
        });
    }

    public function forgetState(ThreadId $threadId, string $name, ?string $bot = null): void
    {
        $this->coordinator->withStateLock($threadId, $bot, function () use ($threadId, $name, $bot): void {
            $state = $this->state($threadId, $bot);

            unset($state[$name]);

            $this->threadRow($threadId, $bot, create: true)->forceFill(['state' => $state])->save();
        });
    }

    public function agentConversation(string $bot, ThreadId $threadId, string $agent): ?string
    {
        $thread = $this->threadRow($threadId, $bot);

        if ($thread === null) {
            return null;
        }

        return AgentConversation::query()
            ->where('thread_id', $thread->getKey())
            ->where('agent', $agent)
            ->value('conversation_id');
    }

    public function putAgentConversation(string $bot, ThreadId $threadId, string $agent, string $conversationId): void
    {
        $thread = $this->threadRow($threadId, $bot, create: true);

        try {
            AgentConversation::query()->updateOrCreate(
                ['thread_id' => $thread->getKey(), 'agent' => $agent],
                ['conversation_id' => $conversationId],
            );
        } catch (UniqueConstraintViolationException) {
            AgentConversation::query()
                ->where('thread_id', $thread->getKey())
                ->where('agent', $agent)
                ->update(['conversation_id' => $conversationId]);
        }
    }

    public function appendUserMessage(string $bot, Message $message): bool
    {
        $thread = $this->threadRow($message->threadId, $bot, create: true);
        $row = $message->id === null ? null : $this->messageRow($thread, $message->id);

        if ($row === null) {
            try {
                $created = $thread->messages()->create($this->userMessageAttributes($bot, $message));

                $message->storageId = (int) $created->getKey();
                $this->touchActivity($thread);

                return true;
            } catch (UniqueConstraintViolationException $exception) {
                $row = $this->messageRow($thread, $message->id) ?? throw $exception;
            }
        }

        $message->storageId = (int) $row->getKey();

        if ($row->role === 'assistant') {
            return false;
        }

        if ($message->isEdited()) {
            $row->forceFill([
                ...$this->userMessageAttributes($bot, $message),
                'processed_at' => null,
            ])->save();

            $this->touchActivity($thread);

            return ! $row->trashed();
        }

        return false;
    }

    public function storeCommand(string $bot, Command $command): void
    {
        $thread = $this->threadRow($command->threadId, $bot, create: true);

        if ($command->id !== null && $this->messageRow($thread, $command->id) !== null) {
            return;
        }

        try {
            $thread->messages()->create([
                'role' => 'user',
                'platform_message_id' => $command->id,
                'event_id' => $command->id,
                'author_id' => $command->author->id,
                'author' => $command->author->toArray(),
                'text' => trim('/'.$command->command.' '.$command->text),
                'type' => MessageType::Command,
                'raw' => $command->raw,
                'sent_at' => Date::now(),
                'processed_at' => Date::now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $this->touchActivity($thread);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @param  array<int, Attachment>  $attachments
     */
    public function storeAssistantMessage(?string $bot, SentMessage $sent, string $text, ?array $meta = null, array $attachments = []): void
    {
        try {
            $thread = $this->threadRow($sent->threadId, $bot, create: true);

            if ($sent->id !== '' && $this->messageRow($thread, $sent->id) !== null) {
                return;
            }

            $thread->messages()->create([
                'role' => 'assistant',
                'platform_message_id' => $sent->id === '' ? null : $sent->id,
                'author' => new Author(id: '', name: $bot, isBot: true, isCurrentBot: true)->toArray(),
                'author_id' => '',
                'text' => $text,
                'attachments' => $this->storedAttachments($bot, $attachments),
                'raw' => $sent->raw,
                'meta' => $meta,
                'sent_at' => Date::now(),
                'processed_at' => Date::now(),
            ]);

            $this->touchActivity($thread);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public function updateAssistantMessage(?string $bot, SentMessage $sent, string $text): void
    {
        try {
            $thread = $this->threadRow($sent->threadId, $bot);

            $this->messageRow($thread, $sent->id)?->forceFill([
                'text' => $text,
                'edited_at' => Date::now(),
            ])->save();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public function deleteAssistantMessage(?string $bot, SentMessage $sent): void
    {
        try {
            $row = $this->messageRow($this->threadRow($sent->threadId, $bot), $sent->id);

            if ($row !== null && ! $row->trashed()) {
                $row->delete();
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public function updateUserMessage(string $bot, MessageUpdated $event): void
    {
        if ($event->message->id === null) {
            return;
        }

        $thread = $this->threadRow($event->threadId, $bot, create: true);
        $row = $this->messageRow($thread, $event->message->id);

        if ($row !== null) {
            $row->forceFill([
                'text' => $event->message->text,
                'edited_at' => $event->message->editedAt ?? Date::now(),
                'raw' => $event->message->raw,
            ])->save();

            return;
        }

        if ($event->message->author->isCurrentBot) {
            return;
        }

        try {
            $thread->messages()->create([
                ...$this->userMessageAttributes($bot, $event->message),
                'raw' => $event->message->raw,
                'processed_at' => Date::now(),
            ]);
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function deleteUserMessage(string $bot, MessageDeleted $event): void
    {
        $row = $this->messageRow($this->threadRow($event->threadId, $bot), $event->messageId);

        if ($row !== null && ! $row->trashed()) {
            $row->delete();
        }
    }

    /**
     * @return array<int, Message>
     */
    public function pendingMessages(string $bot, ThreadId $threadId): array
    {
        $thread = $this->threadRow($threadId, $bot);

        if ($thread === null) {
            return [];
        }

        return $this->pendingQuery($thread)
            ->orderBy('id')
            ->get()
            ->map(fn (MessageModel $row): Message => $row->toMessage($thread))
            ->all();
    }

    public function hasPendingMessages(string $bot, ThreadId $threadId): bool
    {
        $thread = $this->threadRow($threadId, $bot);

        return $thread !== null && $this->pendingQuery($thread)->exists();
    }

    /**
     * @param  array<int, Message>  $messages
     */
    public function completePendingMessages(string $bot, ThreadId $threadId, array $messages): void
    {
        foreach ($messages as $message) {
            if ($message->storageId === null) {
                continue;
            }

            $this->messageModel()->newQuery()
                ->withTrashed()
                ->whereKey($message->storageId)
                ->whereNull('processed_at')
                ->where('text', $message->text)
                ->when(
                    $message->editedAt === null,
                    fn (Builder $query): Builder => $query->whereNull('edited_at'),
                    fn (Builder $query): Builder => $query->where('edited_at', $message->editedAt),
                )
                ->update(['processed_at' => Date::now()]);
        }
    }

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(ThreadId $threadId, ?string $bot = null, bool $oldestFirst = false): LazyCollection
    {
        $threads = $this->threadRows($threadId, $bot);

        if ($threads->isEmpty()) {
            return LazyCollection::empty();
        }

        $query = $this->messageModel()->newQuery()->whereIn('thread_id', $threads->keys());

        return ($oldestFirst ? $query->lazyById() : $query->lazyByIdDesc())
            ->map(fn (MessageModel $row): Message => $row->toMessage($threads[$row->thread_id]));
    }

    protected function threadRow(ThreadId $threadId, ?string $bot, bool $create = false): ?ThreadModel
    {
        $attributes = [
            'bot' => $bot ?? '',
            'connection_name' => $threadId->connection,
            'channel' => $threadId->channel,
            'thread' => $threadId->thread ?? '',
        ];

        $query = ConverseManager::$threadModel::query()->where($attributes);

        if (! $create) {
            return $query->first();
        }

        try {
            return $query->firstOrCreate($attributes, ['last_activity_at' => Date::now()]);
        } catch (UniqueConstraintViolationException) {
            return $query->first() ?? throw new RuntimeException('Unable to resolve the Converse thread.');
        }
    }

    /**
     * @return Collection<int, ThreadModel>
     */
    protected function threadRows(ThreadId $threadId, ?string $bot): Collection
    {
        return ConverseManager::$threadModel::query()
            ->where('bot', $bot ?? '')
            ->where('connection_name', $threadId->connection)
            ->where('channel', $threadId->channel)
            ->when($threadId->thread !== null, fn (Builder $query): Builder => $query->where('thread', $threadId->thread))
            ->get()
            ->keyBy(fn (ThreadModel $thread): int => (int) $thread->getKey());
    }

    protected function messageRow(?ThreadModel $thread, ?string $platformMessageId): ?MessageModel
    {
        if ($thread === null || $platformMessageId === null || $platformMessageId === '') {
            return null;
        }

        return $thread->messages()
            ->withTrashed()
            ->where('platform_message_id', $platformMessageId)
            ->first();
    }

    /**
     * @return HasMany<MessageModel, ThreadModel>
     */
    protected function pendingQuery(ThreadModel $thread): HasMany
    {
        return $thread->messages()->where('role', 'user')->whereNull('processed_at');
    }

    /**
     * @param  array<int, Attachment>  $attachments
     * @return array<int, array<string, mixed>>
     */
    protected function storedAttachments(?string $bot, array $attachments): array
    {
        $registered = $bot !== null && $this->bots->has($bot) ? $this->bots->registered($bot) : null;

        return array_map(
            fn (Attachment $attachment): array => $registered !== null && $registered->storesAttachments()
                ? $attachment->storeOn(
                    $this->filesystem,
                    $registered->attachmentDisk(),
                    (string) config('converse.attachments.directory'),
                )->toStoredArray()
                : $attachment->toStoredArray(),
            $attachments,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function userMessageAttributes(string $bot, Message $message): array
    {
        return [
            'role' => 'user',
            'platform_message_id' => $message->id,
            'event_id' => $message->eventId,
            'author_id' => $message->author->id,
            'author' => $message->author->toArray(),
            'text' => $message->text,
            'type' => MessageType::fromMessage($message),
            'attachments' => $this->storedAttachments($bot, $message->attachments),
            'raw' => $message->raw,
            'sent_at' => $message->sentAt ?? Date::now(),
            'edited_at' => $message->editedAt,
        ];
    }

    protected function touchActivity(ThreadModel $thread): void
    {
        $thread->forceFill(['last_activity_at' => Date::now()])->save();
    }

    protected function messageModel(): MessageModel
    {
        return new ConverseManager::$messageModel;
    }
}
