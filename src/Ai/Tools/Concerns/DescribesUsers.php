<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Author;

trait DescribesUsers
{
    /**
     * @return array<string, mixed>
     */
    protected function describeUser(Thread $thread, Author $author): array
    {
        $user = $author->id === $thread->author?->id
            ? $thread->user()
            : Converse::resolveUser($author, $thread->connection());

        if ($user === null && $author->name === null && $author->username === null) {
            $author = $thread->userInfo($author) ?? $author;
        }

        return [
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'email' => $author->email,
            'is_bot' => $author->isBot,
            'user' => $user instanceof Authenticatable ? ['id' => $user->getAuthIdentifier()] : $user,
        ];
    }
}
