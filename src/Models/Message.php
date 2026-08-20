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
use Laravel\Converse\BotEvents\Message as MessageEvent;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\ValueObjects\Author;
use Override;

/**
 * @property int $id
 * @property int $thread_id
 * @property string $role
 * @property MessageType $type
 * @property string|null $external_message_id
 * @property array<string, mixed>|null $author
 * @property string $text
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable $external_sent_at
 * @property CarbonImmutable|null $external_edited_at
 * @property MessageStatus $status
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
            'meta' => 'array',
            'type' => MessageType::class,
            'external_sent_at' => 'immutable_datetime',
            'external_edited_at' => 'immutable_datetime',
            'status' => MessageStatus::class,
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
            isDirectMessage: $thread->isDirectMessage(),
            id: $this->external_message_id,
            meta: $this->meta ?? [],
            sentAt: $this->external_sent_at,
            editedAt: $this->external_edited_at,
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
            : $query->where('external_sent_at', '<', Date::now()->subDays($retention));
    }
}
