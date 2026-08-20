<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Attachment;
use Laravel\Converse\Author;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Message as MessageEvent;
use Laravel\Converse\MessageType;
use Override;

/**
 * @property int $id
 * @property int $thread_id
 * @property string $role
 * @property MessageType $type
 * @property string|null $platform_message_id
 * @property string|null $event_id
 * @property string|null $author_id
 * @property array<string, mixed>|null $author
 * @property string $text
 * @property array<int, array<string, mixed>>|null $attachments
 * @property array<string, mixed>|null $raw
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable|null $edited_at
 * @property CarbonImmutable|null $processed_at
 * @property-read Thread $thread
 */
class Message extends Model
{
    use MassPrunable;
    use SoftDeletes;

    protected $table = 'converse_messages';

    /** @var array<int, string> */
    protected $guarded = [];

    #[Override]
    public function getConnectionName(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'author' => 'array',
            'attachments' => 'array',
            'raw' => 'array',
            'meta' => 'array',
            'type' => MessageType::class,
            'sent_at' => 'immutable_datetime',
            'edited_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(ConverseManager::$threadModel, 'thread_id');
    }

    public function toMessage(Thread $thread): MessageEvent
    {
        $message = new MessageEvent(
            threadId: $thread->threadId(),
            text: $this->text,
            author: is_array($this->author) ? Author::fromStoredArray($this->author) : new Author(''),
            isMention: $this->type === MessageType::Mention,
            isDirectMessage: $this->type === MessageType::DirectMessage,
            id: $this->platform_message_id,
            raw: $this->raw ?? [],
            attachments: array_map(
                Attachment::fromStoredArray(...),
                $this->attachments ?? [],
            ),
            eventId: $this->event_id,
            sentAt: $this->sent_at,
            editedAt: $this->edited_at,
        );

        $message->storageId = (int) $this->getKey();

        return $message;
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $retention = (int) config('converse.storage.retention_days');

        $query = static::query()->withoutGlobalScope(SoftDeletingScope::class);

        return $retention <= 0
            ? $query->whereRaw('1 = 0')
            : $query->where('sent_at', '<', Date::now()->subDays($retention));
    }
}
