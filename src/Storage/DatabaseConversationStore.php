<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Author;
use Laravel\Converse\Command;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Message;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageStatus;
use Laravel\Converse\MessageType;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\Models\AgentConversation;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;
use Laravel\Converse\ThreadType;
use Throwable;

class DatabaseConversationStore implements ConversationStore
{
    public function __construct(
        protected ThreadCoordinator $coordinator,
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
        return ConverseManager::$threadModel::query()
            ->where(Arr::except($this->threadAttributes($threadId, $bot), 'bot'))
            ->whereIn('bot', array_unique([$bot ?? '', '']))
            ->whereNotNull('subscribed_at')
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(ThreadId $threadId, ?string $bot = null): array
    {
        $meta = $this->threadRow($threadId, $bot)?->meta;

        if ($bot !== null && $meta === null) {
            $meta = $this->threadRow($threadId, null)?->meta;
        }

        return is_array($meta) ? $meta : [];
    }

    public function putMeta(ThreadId $threadId, string $name, mixed $value, ?string $bot = null): void
    {
        $this->coordinator->withMetaLock($threadId, $bot, function () use ($threadId, $name, $value, $bot): void {
            $meta = $this->meta($threadId, $bot);

            $meta[$name] = $value;

            $this->threadRow($threadId, $bot, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function forgetMeta(ThreadId $threadId, string $name, ?string $bot = null): void
    {
        $this->coordinator->withMetaLock($threadId, $bot, function () use ($threadId, $name, $bot): void {
            $meta = $this->meta($threadId, $bot);

            unset($meta[$name]);

            $this->threadRow($threadId, $bot, create: true)->forceFill(['meta' => $meta])->save();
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
        AgentConversation::query()->updateOrCreate(
            ['thread_id' => $this->threadRow($threadId, $bot, create: true)->getKey(), 'agent' => $agent],
            ['conversation_id' => $conversationId],
        );
    }

    public function appendUserMessage(string $bot, Message $message): bool
    {
        $thread = $this->threadRow($message->threadId, $bot, create: true, directMessage: $message->isDirectMessage);
        $row = $message->id === null ? null : $this->messageRow($thread, $message->id);

        if ($row === null) {
            try {
                $created = $thread->messages()->create($this->userMessageAttributes($message));

                $message->storageId = (int) $created->getKey();
                $this->touchActivity($thread);

                return true;
            } catch (UniqueConstraintViolationException $exception) {
                $row = $this->messageRow($thread, $message->id) ?? throw $exception;
            }
        }

        $message->storageId = (int) $row->getKey();

        if ($row->role === 'bot') {
            return false;
        }

        if ($message->isEdited()) {
            if ($row->text === $message->text && $row->external_edited_at?->equalTo($message->editedAt) === true) {
                return false;
            }

            $row->forceFill([
                ...$this->userMessageAttributes($message),
                'status' => MessageStatus::Pending,
            ])->save();

            $this->touchActivity($thread);

            return ! $row->trashed();
        }

        return false;
    }

    public function storeCommand(string $bot, Command $command): void
    {
        $thread = $this->threadRow($command->threadId, $bot, create: true, directMessage: $command->isDirectMessage);

        if ($command->id !== null && $this->messageRow($thread, $command->id) !== null) {
            return;
        }

        try {
            $thread->messages()->create([
                'role' => 'user',
                'external_message_id' => $command->id,
                'author' => $command->author->toArray(),
                'text' => trim('/'.$command->command.' '.$command->text),
                'type' => MessageType::Command,
                'meta' => ['raw' => $command->raw],
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $this->touchActivity($thread);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function storeBotMessage(?string $bot, SentMessage $sent, string $text, ?array $meta = null): void
    {
        try {
            $thread = $this->threadRow($sent->threadId, $bot, create: true);

            if ($sent->id !== '' && $this->messageRow($thread, $sent->id) !== null) {
                return;
            }

            $thread->messages()->create([
                'role' => 'bot',
                'external_message_id' => $sent->id === '' ? null : $sent->id,
                'author' => new Author(id: '', name: $bot, isBot: true, isCurrentBot: true)->toArray(),
                'text' => $text,
                'type' => MessageType::Message,
                'meta' => [...($meta ?? []), 'raw' => $sent->raw],
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);

            $this->touchActivity($thread);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public function updateBotMessage(?string $bot, SentMessage $sent, string $text): void
    {
        try {
            $thread = $this->threadRow($sent->threadId, $bot);

            $this->messageRow($thread, $sent->id)?->forceFill([
                'text' => $text,
                'external_edited_at' => Date::now(),
            ])->save();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public function deleteBotMessage(?string $bot, SentMessage $sent): void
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

        $thread = $this->threadRow($event->threadId, $bot, create: true, directMessage: $event->isDirectMessage);
        $row = $this->messageRow($thread, $event->message->id);

        if ($row !== null) {
            $row->forceFill([
                'text' => $event->message->text,
                'external_edited_at' => $event->message->editedAt ?? Date::now(),
                'meta' => $event->message->meta,
            ])->save();

            return;
        }

        if ($event->message->author->isCurrentBot) {
            return;
        }

        try {
            $thread->messages()->create([
                ...$this->userMessageAttributes($event->message),
                'meta' => $event->message->meta,
                'status' => MessageStatus::Processed,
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
                ->where('status', MessageStatus::Pending)
                ->where('text', $message->text)
                ->when(
                    $message->editedAt === null,
                    fn (Builder $query): Builder => $query->whereNull('external_edited_at'),
                    fn (Builder $query): Builder => $query->where('external_edited_at', $message->editedAt),
                )
                ->update(['status' => MessageStatus::Processed]);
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

    protected function threadRow(ThreadId $threadId, ?string $bot, bool $create = false, ?bool $directMessage = null): ?ThreadModel
    {
        $attributes = $this->threadAttributes($threadId, $bot);

        $query = ConverseManager::$threadModel::query()->where($attributes);

        $type = ThreadType::fromDirectMessage($directMessage);

        $thread = $create
            ? $query->firstOrCreate($attributes, ['type' => $type])
            : $query->first();

        if ($thread !== null && $type !== null && $thread->type !== $type) {
            $thread->forceFill(['type' => $type])->save();
        }

        return $thread;
    }

    /**
     * @return array<string, mixed>
     */
    protected function threadAttributes(ThreadId $threadId, ?string $bot): array
    {
        return [
            'bot' => $bot ?? '',
            'connection' => $threadId->connection,
            'external_id' => $threadId->externalId(),
        ];
    }

    /**
     * @return Collection<int, ThreadModel>
     */
    protected function threadRows(ThreadId $threadId, ?string $bot): Collection
    {
        return ConverseManager::$threadModel::query()
            ->where('bot', $bot ?? '')
            ->where('connection', $threadId->connection)
            ->when(
                $threadId->thread !== null,
                fn (Builder $query): Builder => $query->where('external_id', $threadId->externalId()),
                fn (Builder $query): Builder => $query->where(fn (Builder $nested): Builder => $nested
                    ->where('external_id', $threadId->channelId()->externalId())
                    ->orWhereRaw(
                        "external_id like ? escape '!'",
                        [str_replace(['%', '_'], ['!%', '!_'], $threadId->channelId()->externalIdPrefix()).'%'],
                    )),
            )
            ->get()
            ->keyBy(fn (ThreadModel $thread): int => (int) $thread->getKey());
    }

    protected function messageRow(?ThreadModel $thread, ?string $externalMessageId): ?MessageModel
    {
        if ($thread === null || $externalMessageId === null || $externalMessageId === '') {
            return null;
        }

        return $thread->messages()
            ->withTrashed()
            ->where('external_message_id', $externalMessageId)
            ->first();
    }

    /**
     * @return HasMany<MessageModel, ThreadModel>
     */
    protected function pendingQuery(ThreadModel $thread): HasMany
    {
        return $thread->messages()->where('role', 'user')->where('status', MessageStatus::Pending);
    }

    /**
     * @return array<string, mixed>
     */
    protected function userMessageAttributes(Message $message): array
    {
        return [
            'role' => 'user',
            'external_message_id' => $message->id,
            'author' => $message->author->toArray(),
            'text' => $message->text,
            'type' => MessageType::fromMessage($message),
            'meta' => $message->meta,
            'external_sent_at' => $message->sentAt ?? Date::now(),
            'external_edited_at' => $message->editedAt,
            'status' => MessageStatus::Pending,
        ];
    }

    protected function touchActivity(ThreadModel $thread): void
    {
        $thread->touch();
    }

    protected function messageModel(): MessageModel
    {
        return new ConverseManager::$messageModel;
    }
}
