<?php

declare(strict_types=1);

namespace Laravel\Converse\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Laravel\Converse\ThreadId;

/** @implements CastsAttributes<ThreadId, ThreadId> */
class AsThreadId implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?ThreadId
    {
        return $value === null
            ? null
            : ThreadId::decode($attributes['connection'].':'.$value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (is_string($value)) {
            return [$key => $value];
        }

        if (! $value instanceof ThreadId) {
            throw new InvalidArgumentException("The [{$key}] attribute must be a ".ThreadId::class.' instance.');
        }

        return [
            'connection' => $value->connection,
            $key => $value->externalId(),
        ];
    }
}
