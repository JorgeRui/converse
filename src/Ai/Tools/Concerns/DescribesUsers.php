<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\ValueObjects\Author;

trait DescribesUsers
{
    /**
     * @param  Authenticatable|array<string, mixed>|null  $user
     */
    protected function describeUser(Author $author, Authenticatable|array|null $user): string
    {
        return json_encode([
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'email' => $author->email,
            'is_bot' => $author->isBot,
            'user' => $user instanceof Authenticatable ? ['id' => $user->getAuthIdentifier()] : $user,
        ], JSON_THROW_ON_ERROR);
    }
}
