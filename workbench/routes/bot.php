<?php

use Illuminate\Foundation\Auth\User;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Author;
use Workbench\App\Ai\KnowledgeAgent;
use Workbench\App\Bots\KnowledgeBot;

Converse::resolveUsersUsing(function (Author $author, string $connection): ?User {
    if (! config('converse.demo.resolve_users', false)) {
        return null;
    }

    return tap(new User, function (User $user) use ($author, $connection): void {
        $user->forceFill([
            'id' => crc32($connection.':'.$author->id),
            'name' => $author->name ?? $author->username ?? $author->id,
            'email' => $author->email ?? "{$author->id}@{$connection}.demo",
        ]);
    });
});

Converse::bot('knowledge', KnowledgeBot::class)->connection('slack', 'telegram', 'whatsapp');

if (config('converse.demo.agent', false)) {
    Converse::agent('knowledge-agent', KnowledgeAgent::class)->connection('slack', 'telegram', 'whatsapp');
}
