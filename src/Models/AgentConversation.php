<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Converse\ConverseManager;
use Override;

/**
 * @property int $id
 * @property int $thread_id
 * @property string $agent
 * @property string $conversation_id
 * @property-read Thread $thread
 */
class AgentConversation extends Model
{
    protected $table = 'converse_thread_agent_conversations';

    /** @var array<int, string> */
    protected $guarded = [];

    #[Override]
    public function getConnectionName(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnectionName();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(ConverseManager::$threadModel, 'thread_id');
    }
}
