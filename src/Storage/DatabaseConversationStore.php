<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Casts\UtcMicrosecondTimestamp;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;
use Laravel\Converse\ValueObjects\User;

class DatabaseConversationStore implements ConversationStore
{
    protected const int MAX_PENDING = 50;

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

    public function startedThread(string $bot, ThreadId $threadId): bool
    {
        if ($threadId->thread === null) {
            return false;
        }

        return $this->messageModel()->newQuery()
            ->where('role', 'bot')
            ->where('external_id', $threadId->thread)
            ->whereHas('thread', fn (Builder $query): Builder => $query
                ->where('bot', $bot)
                ->where('connection', $threadId->connection)
                ->where('external_id', $threadId->channelId()->externalId()))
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

    public function agentConversation(string $bot, ThreadId $threadId): ?string
    {
        $conversationId = $this->threadRow($threadId, $bot)?->agent_conversation_id;

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(string $bot, ThreadId $threadId, string $conversationId): void
    {
        $this->threadRow($threadId, $bot, create: true)
            ->forceFill(['agent_conversation_id' => $conversationId])
            ->save();
    }

    public function appendUserMessage(string $bot, Message $message): bool
    {
        $thread = $this->threadRow($message->threadId, $bot, create: true, directMessage: $message->isDirectMessage);
        $row = $this->messageRow($thread, $message->id);

        if (! $row instanceof MessageModel) {
            try {
                $created = $thread->messages()->create($this->userMessageAttributes($message));

                $message->storageId = (int) $created->getKey();
                $thread->touch();

                return true;
            } catch (UniqueConstraintViolationException $exception) {
                $row = $this->messageRow($thread, $message->id) ?? throw $exception;
            }
        }

        $message->storageId = (int) $row->getKey();

        if ($row->role === 'bot' || ! $message->isEdited()) {
            return false;
        }

        if ($row->text === $message->text && $row->external_edited_at?->equalTo($message->editedAt) === true) {
            return false;
        }

        $row->forceFill([
            ...$this->userMessageAttributes($message),
            'status' => MessageStatus::Pending,
        ])->save();

        $thread->touch();

        return ! $row->trashed();
    }

    public function storeCommand(string $bot, Command $command): void
    {
        $thread = $this->threadRow($command->threadId, $bot, create: true, directMessage: $command->isDirectMessage);

        if ($this->messageRow($thread, $command->id) instanceof MessageModel) {
            return;
        }

        try {
            $thread->messages()->create([
                'role' => 'user',
                'external_id' => $command->id,
                'external_user' => $command->user->toArray(),
                'text' => trim('/'.$command->command.' '.$command->text),
                'type' => MessageType::Command,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $thread->touch();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<int, Attachment>  $attachments
     */
    public function storeBotMessage(?string $bot, SentMessage $sent, string $text, array $meta = [], array $attachments = []): void
    {
        try {
            $thread = $this->threadRow($sent->threadId, $bot, create: true);

            if ($sent->id !== '' && $this->messageRow($thread, $sent->id) instanceof MessageModel) {
                return;
            }

            $thread->messages()->create([
                'role' => 'bot',
                'external_id' => $sent->id === '' ? null : $sent->id,
                'external_user' => new User(id: '', name: $bot, isBot: true, isSelf: true)->toArray(),
                'text' => $text,
                'type' => MessageType::Message,
                'meta' => $meta,
                'attachments' => $attachments,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);

            $thread->touch();
        } catch (QueryException $queryException) {
            report($queryException);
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
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function deleteBotMessage(?string $bot, SentMessage $sent): void
    {
        try {
            $row = $this->messageRow($this->threadRow($sent->threadId, $bot), $sent->id);

            if ($row instanceof MessageModel && ! $row->trashed()) {
                $row->delete();
            }
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function isBotMessage(ThreadId $threadId, string $messageId, ?string $bot = null): bool
    {
        $threads = $this->threadRows($threadId->channelId()->toThreadId(), $bot);

        if ($threads->isEmpty()) {
            return false;
        }

        return $this->messageModel()->newQuery()
            ->withTrashed()
            ->whereIn('thread_id', $threads->keys()->all())
            ->where('external_id', $messageId)
            ->where('role', 'bot')
            ->exists();
    }

    public function updateUserMessage(string $bot, MessageUpdated $event): void
    {
        if ($event->message->id === null) {
            return;
        }

        $thread = $this->threadRow($event->threadId, $bot, create: true, directMessage: $event->isDirectMessage);
        $row = $this->messageRow($thread, $event->message->id);

        if ($row instanceof MessageModel) {
            $row->forceFill([
                'text' => $event->message->text,
                'external_edited_at' => $event->message->editedAt ?? Date::now(),
                'meta' => Arr::except($event->message->meta, 'raw'),
                'attachments' => $this->storedAttachments($event->message),
            ])->save();

            return;
        }

        if ($event->message->user->isSelf) {
            return;
        }

        try {
            $thread->messages()->create([
                ...$this->userMessageAttributes($event->message),
                'status' => MessageStatus::Processed,
            ]);
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function deleteUserMessage(string $bot, MessageDeleted $event): void
    {
        $row = $this->messageRow($this->threadRow($event->threadId, $bot), $event->messageId);

        if ($row instanceof MessageModel && ! $row->trashed()) {
            $row->delete();
        }
    }

    /**
     * @return array<int, Message>
     */
    public function pendingMessages(string $bot, ThreadId $threadId): array
    {
        $thread = $this->threadRow($threadId, $bot);

        if (! $thread instanceof ThreadModel) {
            return [];
        }

        return $this->pendingQuery($thread)
            ->orderBy('external_sent_at')
            ->orderBy('id')
            ->limit(self::MAX_PENDING)
            ->get()
            ->map(fn (MessageModel $row): Message => $row->toMessage($thread))
            ->all();
    }

    public function hasPendingMessages(string $bot, ThreadId $threadId): bool
    {
        $thread = $this->threadRow($threadId, $bot);

        return $thread instanceof ThreadModel && $this->pendingQuery($thread)->exists();
    }

    public function completeUserMessage(string $bot, Message $message): void
    {
        if ($message->storageId === null) {
            return;
        }

        $this->messageModel()->newQuery()
            ->withTrashed()
            ->whereKey($message->storageId)
            ->where('status', MessageStatus::Pending)
            ->when(
                $message->editedAt,
                fn (Builder $query, DateTimeImmutable $editedAt): Builder => $query->where('external_edited_at', UtcMicrosecondTimestamp::format($editedAt)),
                fn (Builder $query): Builder => $query->whereNull('external_edited_at'),
            )
            ->update(['status' => MessageStatus::Processed]);
    }

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(ThreadId $threadId, ?string $bot = null, ?int $limit = null, ?string $cursor = null): LazyCollection
    {
        $threads = $this->threadRows($threadId, $bot)->all();

        if ($threads === []) {
            return LazyCollection::empty();
        }

        $query = $this->messageModel()->newQuery()->whereIn('thread_id', array_keys($threads));

        if ($cursor !== null && $cursor !== '') {
            $seek = (clone $query)->where('external_id', $cursor)->value('id');

            if ($seek === null) {
                return LazyCollection::empty();
            }

            $query->where('id', '<', $seek);
        }

        $messages = $query->lazyByIdDesc()
            ->map(fn (MessageModel $row): Message => $row->toMessage($threads[$row->thread_id]));

        return $limit === null ? $messages : $messages->take($limit);
    }

    /**
     * @return ($create is true ? ThreadModel : ThreadModel|null)
     */
    protected function threadRow(ThreadId $threadId, ?string $bot, bool $create = false, ?bool $directMessage = null): ?ThreadModel
    {
        $attributes = $this->threadAttributes($threadId, $bot);

        $query = ConverseManager::$threadModel::query()->where($attributes);

        $type = $directMessage === null ? null : ThreadType::fromDirectMessage($directMessage);

        $thread = $create
            ? $query->firstOrCreate($attributes, ['type' => $type ?? ThreadType::Channel])
            : $query->first();

        if ($thread !== null && $type instanceof ThreadType && $thread->type !== $type) {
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

    protected function messageRow(?ThreadModel $thread, ?string $externalId): ?MessageModel
    {
        if (! $thread instanceof ThreadModel || $externalId === null || $externalId === '') {
            return null;
        }

        return $thread->messages()
            ->withTrashed()
            ->where('external_id', $externalId)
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
     * @return array<int, Attachment>
     */
    protected function storedAttachments(Message $message): array
    {
        return [...$message->attachments, ...$message->unavailable];
    }

    /**
     * @return array<string, mixed>
     */
    protected function userMessageAttributes(Message $message): array
    {
        return [
            'role' => 'user',
            'external_id' => $message->id,
            'external_user' => $message->user->toArray(),
            'text' => $message->text,
            'type' => MessageType::fromMessage($message),
            'meta' => Arr::except($message->meta, 'raw'),
            'attachments' => $this->storedAttachments($message),
            'external_sent_at' => $message->sentAt,
            'external_edited_at' => $message->editedAt,
            'status' => MessageStatus::Pending,
        ];
    }

    protected function messageModel(): MessageModel
    {
        return new ConverseManager::$messageModel;
    }
}
