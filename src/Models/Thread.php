<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\ThreadId;
use Override;

/**
 * @property int $id
 * @property string $bot
 * @property string $connection
 * @property string $channel
 * @property string $thread
 * @property CarbonImmutable|null $subscribed_at
 * @property array<string, mixed>|null $state
 * @property CarbonImmutable|null $last_activity_at
 */
class Thread extends Model
{
    use MassPrunable;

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
            'state' => 'array',
            'subscribed_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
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
        return new ThreadId(
            $this->getAttribute('connection'),
            $this->channel,
            $this->thread === '' ? null : $this->thread,
        );
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $retention = (int) config('converse.storage.retention_days');

        return $retention <= 0
            ? static::query()->whereRaw('1 = 0')
            : static::query()->where('last_activity_at', '<', Date::now()->subDays($retention));
    }
}
