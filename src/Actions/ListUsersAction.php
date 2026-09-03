<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\User;

class ListUsersAction extends Action
{
    public function __construct(protected ListMessagesAction $listMessagesAction) {}

    /**
     * @return array<int, User>
     */
    public function handle(Thread $thread): array
    {
        return collect($this->listMessagesAction->handle($thread))
            ->reject(fn (Message $message): bool => $message->user->isBot || $message->user->id === '')
            ->map(fn (Message $message): User => $message->user)
            ->unique(fn (User $user): string => $user->id)
            ->values()
            ->all();
    }
}
