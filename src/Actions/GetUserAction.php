<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\User;

class GetUserAction extends Action
{
    public function handle(Thread $thread, User|string $user): ?User
    {
        $id = $user instanceof User ? $user->id : $user;

        return $id === ''
            ? null
            : $this->optionalDriverFor($thread, SupportsGetUsers::class)?->userInfo($id);
    }
}
