<?php

declare(strict_types=1);

namespace Laravel\Converse\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Laravel\Converse\ValueObjects\ThreadId;

/** @implements CastsAttributes<ThreadId, ThreadId|string> */
class AsThreadId implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?ThreadId
    {
        if ($value === null) {
            return null;
        }

        if (! array_key_exists('connection', $attributes)) {
            throw new InvalidIdentifierException("The [connection] attribute must be selected to cast [{$key}].");
        }

        return ThreadId::fromExternalId((string) $attributes['connection'], (string) $value);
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
            throw new InvalidIdentifierException(sprintf('The [%s] attribute must be a [%s] instance.', $key, ThreadId::class));
        }

        return [
            'connection' => $value->connection,
            $key => $value->externalId(),
        ];
    }
}
