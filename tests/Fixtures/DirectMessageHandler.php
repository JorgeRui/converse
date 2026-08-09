<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Message;

class DirectMessageHandler implements HandlesDirectMessages
{
    public static ?Closure $callback = null;

    public function handleDirectMessage(Message $message): void
    {
        if (self::$callback instanceof Closure) {
            (self::$callback)($message);
        }
    }
}
