<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesDirectMessages;

class DirectMessageHandler implements HandlesDirectMessages
{
    public static ?Closure $callback = null;

    public function handleDirectMessage(Message $message): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)($message);
        }
    }
}
