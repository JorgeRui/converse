<?php

declare(strict_types=1);

namespace Laravel\Converse\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Converse\User;

/**
 * @property int $id
 * @property string $connection
 * @property string $external_id
 * @property array<string, mixed>|null $external_user
 * @property string $account_type
 * @property int|string $account_id
 */
class LinkedAccount extends Model
{
    protected $table = 'converse_linked_accounts';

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
            'external_user' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function account(): MorphTo
    {
        return $this->morphTo();
    }

    public function isOwnedBy(Model $account): bool
    {
        return $this->account_type === $account->getMorphClass() && (string) $this->account_id === (string) $account->getKey();
    }

    public function user(): User
    {
        return User::fromStoredArray($this->external_user ?? ['id' => $this->external_id]);
    }
}
