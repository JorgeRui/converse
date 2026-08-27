<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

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
        $author = $thread->userInfo($author) ?? $author;

        return [
            'id' => $author->id,
            'name' => $author->name,
            'username' => $author->username,
            'is_bot' => $author->isBot,
        ];
    }
}
