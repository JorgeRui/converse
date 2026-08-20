<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Converse\Casts\AsThreadId;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\ValueObjects\ThreadId;
use Override;

/**
 * @property int $id
 * @property string $bot
 * @property string $connection
 * @property ThreadId $external_id
 * @property ThreadType|null $type
 * @property string|null $agent_conversation_id
 * @property CarbonImmutable|null $subscribed_at
 * @property array<string, mixed>|null $meta
 */
class Thread extends Model
{
    protected $table = 'converse_threads';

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
            'external_id' => AsThreadId::class,
            'type' => ThreadType::class,
            'meta' => 'array',
            'subscribed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ConverseManager::$messageModel, 'thread_id');
    }

    public function threadId(): ThreadId
    {
        return $this->external_id;
    }

    public function isDirectMessage(): bool
    {
        return $this->type === ThreadType::DirectMessage;
    }
}
