<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Casts\AsThreadId;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\ValueObjects\ThreadId;

/**
 * @property int $id
 * @property string $bot
 * @property string $connection
 * @property ThreadId $external_id
 * @property ThreadType $type
 * @property string|null $agent_conversation_id
 * @property CarbonImmutable|null $subscribed_at
 * @property array<string, mixed>|null $meta
 */
class Thread extends Model
{
    use Prunable;

    protected const int PRUNE_CHUNK = 1000;

    protected $table = 'converse_threads';

    /** @var array<int, string> */
    protected $guarded = [];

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

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Date::now()->subDays(max(1, (int) config('converse.storage.retention')));

        return static::query()
            ->whereNull('subscribed_at')
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('messages', fn (Builder $query): Builder => $query->where('created_at', '>', $cutoff));
    }

    protected function pruning(): void
    {
        $this->messages()
            ->withTrashed()
            ->select(['id', 'attachments'])
            ->chunkById(self::PRUNE_CHUNK, function (Collection $messages): void {
                $messages->each->purge();
            });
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
