<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMessages;

class MessageHandler implements HandlesMessages
{
    public static ?Closure $callback = null;

    public function handleMessage(Message $message): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)($message);
        }
    }
}
