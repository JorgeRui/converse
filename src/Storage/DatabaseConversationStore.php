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
use Laravel\Converse\Attachment;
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
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class DatabaseConversationStore implements ConversationStore
{
    protected const int MAX_PENDING = 50;

    public function __construct(
        protected ThreadCoordinator $coordinator,
    ) {}

    public function subscribe(Thread $thread, ?string $bot = null): void
    {
        $this->threadRow($thread, $bot, create: true)->forceFill(['subscribed_at' => Date::now()])->save();
    }

    public function unsubscribe(Thread $thread, ?string $bot = null): void
    {
        $this->threadRow($thread, $bot)?->forceFill(['subscribed_at' => null])->save();

        if ($bot !== null) {
            $this->threadRow($thread, null)?->forceFill(['subscribed_at' => null])->save();
        }
    }

    public function isSubscribed(Thread $thread, ?string $bot = null): bool
    {
        return ConverseManager::threadModel()::query()
            ->where(Arr::except($this->threadAttributes($thread, $bot), 'bot'))
            ->whereIn('bot', array_unique([$bot ?? '', '']))
            ->whereNotNull('subscribed_at')
            ->exists();
    }

    public function startedThread(string $bot, Thread $thread): bool
    {
        if ($thread->thread() === null) {
            return false;
        }

        return $this->messageModel()->newQuery()
            ->where('role', 'bot')
            ->where('external_id', $thread->thread())
            ->whereHas('thread', fn (Builder $query): Builder => $query
                ->where('bot', $bot)
                ->where('connection', $thread->connection())
                ->where('external_id', $thread->forChannel()->externalId()))
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(Thread $thread, ?string $bot = null): array
    {
        $meta = $this->threadRow($thread, $bot)?->meta;

        if ($bot !== null && $meta === null) {
            $meta = $this->threadRow($thread, null)?->meta;
        }

        return is_array($meta) ? $meta : [];
    }

    public function putMeta(Thread $thread, string $name, mixed $value, ?string $bot = null): void
    {
        $this->coordinator->withMetaLock($thread, $bot, function () use ($thread, $name, $value, $bot): void {
            $meta = $this->meta($thread, $bot);

            $meta[$name] = $value;

            $this->threadRow($thread, $bot, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function forgetMeta(Thread $thread, string $name, ?string $bot = null): void
    {
        $this->coordinator->withMetaLock($thread, $bot, function () use ($thread, $name, $bot): void {
            $meta = $this->meta($thread, $bot);

            unset($meta[$name]);

            $this->threadRow($thread, $bot, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function agentConversation(string $bot, Thread $thread): ?string
    {
        $conversationId = $this->threadRow($thread, $bot)?->agent_conversation_id;

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(string $bot, Thread $thread, string $conversationId): void
    {
        $this->threadRow($thread, $bot, create: true)
            ->forceFill(['agent_conversation_id' => $conversationId])
            ->save();
    }

    public function appendUserMessage(string $bot, Message $message): bool
    {
        $threadRow = $this->threadRow($message->thread(), $bot, create: true, directMessage: $message->isDirectMessage());
        $row = $this->messageRow($threadRow, $message->id());

        if (! $row instanceof MessageModel) {
            try {
                $created = $threadRow->messages()->create($this->userMessageAttributes($message));

                $message->withStorageId((int) $created->getKey());
                $threadRow->touch();

                return true;
            } catch (UniqueConstraintViolationException $exception) {
                $row = $this->messageRow($threadRow, $message->id()) ?? throw $exception;
            }
        }

        $message->withStorageId((int) $row->getKey());

        if ($row->role === 'bot' || ! $message->isEdited()) {
            return false;
        }

        if ($row->text === $message->text() && $row->external_edited_at?->equalTo($message->editedAt()) === true) {
            return false;
        }

        $row->forceFill([
            ...$this->userMessageAttributes($message),
            'status' => MessageStatus::Pending,
        ])->save();

        $threadRow->touch();

        return ! $row->trashed();
    }

    public function storeCommand(string $bot, Command $command): void
    {
        $threadRow = $this->threadRow($command->thread(), $bot, create: true, directMessage: $command->isDirectMessage());

        if ($this->messageRow($threadRow, $command->id()) instanceof MessageModel) {
            return;
        }

        try {
            $threadRow->messages()->create([
                'role' => 'user',
                'external_id' => $command->id(),
                'external_user' => $command->user()->toArray(),
                'text' => trim('/'.$command->command().' '.$command->text()),
                'type' => MessageType::Command,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $threadRow->touch();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<int, Attachment>  $attachments
     */
    public function storeBotMessage(?string $bot, SentMessage $sent, string $text, array $meta = [], array $attachments = []): void
    {
        try {
            $threadRow = $this->threadRow($sent->thread(), $bot, create: true);

            if ($sent->id() !== '' && $this->messageRow($threadRow, $sent->id()) instanceof MessageModel) {
                return;
            }

            $threadRow->messages()->create([
                'role' => 'bot',
                'external_id' => $sent->id() === '' ? null : $sent->id(),
                'external_user' => new User(id: '', name: $bot, isBot: true, isSelf: true)->toArray(),
                'text' => $text,
                'type' => MessageType::Message,
                'meta' => $meta,
                'attachments' => $attachments,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Processed,
            ]);

            $threadRow->touch();
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function updateBotMessage(?string $bot, SentMessage $sent, string $text): void
    {
        try {
            $threadRow = $this->threadRow($sent->thread(), $bot);

            $this->messageRow($threadRow, $sent->id())?->forceFill([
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
            $row = $this->messageRow($this->threadRow($sent->thread(), $bot), $sent->id());

            if ($row instanceof MessageModel && ! $row->trashed()) {
                $row->delete();
            }
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function isBotMessage(Thread $thread, string $messageId, ?string $bot = null): bool
    {
        $threadRows = $this->threadRows($thread->forChannel(), $bot);

        if ($threadRows->isEmpty()) {
            return false;
        }

        return $this->messageModel()->newQuery()
            ->withTrashed()
            ->whereIn('thread_id', $threadRows->keys()->all())
            ->where('external_id', $messageId)
            ->where('role', 'bot')
            ->exists();
    }

    public function updateUserMessage(string $bot, MessageUpdated $event, bool $create = true): void
    {
        if ($event->message()->id() === null) {
            return;
        }

        $threadRow = $this->threadRow($event->thread(), $bot, directMessage: $event->isDirectMessage());
        $row = $this->messageRow($threadRow, $event->message()->id());

        if ($row instanceof MessageModel) {
            $row->forceFill([
                'text' => $event->message()->text(),
                'external_edited_at' => $event->message()->editedAt() ?? Date::now(),
                'meta' => Arr::except($event->message()->meta(), 'raw'),
                'attachments' => $this->storedAttachments($event->message()),
            ])->save();

            return;
        }

        if (! $create || $event->message()->user()->isSelf()) {
            return;
        }

        $threadRow ??= $this->threadRow($event->thread(), $bot, create: true, directMessage: $event->isDirectMessage());

        try {
            $threadRow->messages()->create([
                ...$this->userMessageAttributes($event->message()),
                'status' => MessageStatus::Processed,
            ]);
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function deleteUserMessage(string $bot, MessageDeleted $event): void
    {
        $row = $this->messageRow($this->threadRow($event->thread(), $bot), $event->messageId());

        if ($row instanceof MessageModel && ! $row->trashed()) {
            $row->delete();
        }
    }

    /**
     * @return array<int, Message>
     */
    public function pendingMessages(string $bot, Thread $thread): array
    {
        $threadRow = $this->threadRow($thread, $bot);

        if (! $threadRow instanceof ThreadModel) {
            return [];
        }

        return $this->pendingQuery($threadRow)
            ->orderBy('external_sent_at')
            ->orderBy('id')
            ->limit(static::MAX_PENDING)
            ->get()
            ->map(fn (MessageModel $row): Message => $row->setRelation('thread', $threadRow)->toOriginal())
            ->all();
    }

    public function hasPendingMessages(string $bot, Thread $thread): bool
    {
        $threadRow = $this->threadRow($thread, $bot);

        return $threadRow instanceof ThreadModel && $this->pendingQuery($threadRow)->exists();
    }

    public function completeUserMessage(string $bot, Message $message): void
    {
        if ($message->storageId() === null) {
            return;
        }

        $this->messageModel()->newQuery()
            ->withTrashed()
            ->whereKey($message->storageId())
            ->where('status', MessageStatus::Pending)
            ->when(
                $message->editedAt(),
                fn (Builder $query, DateTimeImmutable $editedAt): Builder => $query->where('external_edited_at', UtcMicrosecondTimestamp::format($editedAt)),
                fn (Builder $query): Builder => $query->whereNull('external_edited_at'),
            )
            ->update(['status' => MessageStatus::Processed]);
    }

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(Thread $thread, ?string $bot = null, ?int $limit = null, ?string $cursor = null): LazyCollection
    {
        $threadRows = $this->threadRows($thread, $bot)->all();

        if ($threadRows === []) {
            return LazyCollection::empty();
        }

        $query = $this->messageModel()->newQuery()->whereIn('thread_id', array_keys($threadRows));

        if ($cursor !== null && $cursor !== '') {
            $seek = (clone $query)->where('external_id', $cursor)->value('id');

            if ($seek === null) {
                return LazyCollection::empty();
            }

            $query->where('id', '<', $seek);
        }

        $messages = $query->lazyByIdDesc()
            ->map(fn (MessageModel $row): Message => $row->setRelation('thread', $threadRows[$row->thread_id])->toOriginal());

        return $limit === null ? $messages : $messages->take($limit);
    }

    /**
     * @return ($create is true ? ThreadModel : ThreadModel|null)
     */
    protected function threadRow(Thread $thread, ?string $bot, bool $create = false, ?bool $directMessage = null): ?ThreadModel
    {
        $attributes = $this->threadAttributes($thread, $bot);

        $query = ConverseManager::threadModel()::query()->where($attributes);

        $type = $directMessage === null ? null : ThreadType::fromDirectMessage($directMessage);

        $threadRow = $create
            ? $query->firstOrCreate($attributes, ['type' => $type ?? ThreadType::Channel])
            : $query->first();

        if ($threadRow !== null && $type instanceof ThreadType && $threadRow->type !== $type) {
            $threadRow->forceFill(['type' => $type])->save();
        }

        return $threadRow;
    }

    /**
     * @return array<string, mixed>
     */
    protected function threadAttributes(Thread $thread, ?string $bot): array
    {
        return [
            'bot' => $bot ?? '',
            'connection' => $thread->connection(),
            'external_id' => $thread->externalId(),
        ];
    }

    /**
     * @return Collection<int, ThreadModel>
     */
    protected function threadRows(Thread $thread, ?string $bot): Collection
    {
        return ConverseManager::threadModel()::query()
            ->where('bot', $bot ?? '')
            ->where('connection', $thread->connection())
            ->when(
                $thread->thread() !== null,
                fn (Builder $query): Builder => $query->where('external_id', $thread->externalId()),
                fn (Builder $query): Builder => $query->where(fn (Builder $nested): Builder => $nested
                    ->where('external_id', $thread->forChannel()->externalId())
                    ->orWhereRaw(
                        "external_id like ? escape '!'",
                        [str_replace(['%', '_'], ['!%', '!_'], $thread->externalIdPrefix()).'%'],
                    )),
            )
            ->get()
            ->keyBy(fn (ThreadModel $threadRow): int => (int) $threadRow->getKey());
    }

    protected function messageRow(?ThreadModel $threadRow, ?string $externalId): ?MessageModel
    {
        if (! $threadRow instanceof ThreadModel || $externalId === null || $externalId === '') {
            return null;
        }

        return $threadRow->messages()
            ->withTrashed()
            ->where('external_id', $externalId)
            ->first();
    }

    /**
     * @return HasMany<MessageModel, ThreadModel>
     */
    protected function pendingQuery(ThreadModel $threadRow): HasMany
    {
        return $threadRow->messages()->where('role', 'user')->where('status', MessageStatus::Pending);
    }

    /**
     * @return array<int, Attachment>
     */
    protected function storedAttachments(Message $message): array
    {
        return [...$message->attachments(), ...$message->unavailable()];
    }

    /**
     * @return array<string, mixed>
     */
    protected function userMessageAttributes(Message $message): array
    {
        return [
            'role' => 'user',
            'external_id' => $message->id(),
            'external_user' => $message->user()->toArray(),
            'text' => $message->text(),
            'type' => MessageType::fromMessage($message),
            'meta' => Arr::except($message->meta(), 'raw'),
            'attachments' => $this->storedAttachments($message),
            'external_sent_at' => $message->sentAt(),
            'external_edited_at' => $message->editedAt(),
            'status' => MessageStatus::Pending,
        ];
    }

    protected function messageModel(): MessageModel
    {
        return new (ConverseManager::messageModel());
    }
}
