<?php

use Illuminate\Foundation\Auth\User;
use Laravel\Converse\Author;
use Laravel\Converse\Facades\Converse;
use Workbench\App\Ai\KnowledgeAgent;
use Workbench\App\Bots\KnowledgeBot;

Converse::resolveUsersUsing(function (Author $author, string $connection): ?User {
    if (! env('CONVERSE_DEMO_RESOLVE_USERS', false)) {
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

$bot = Converse::bot('knowledge', KnowledgeBot::class)
    ->connection('slack', 'telegram', 'discord');

if (env('CONVERSE_DEMO_AGENT', false)) {
    $bot->agent(KnowledgeAgent::class);
}
