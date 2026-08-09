<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Message;

class MessageHandler implements HandlesMessages
{
    public static ?Closure $callback = null;

    public function handleMessage(Message $message): void
    {
        if (self::$callback instanceof Closure) {
            (self::$callback)($message);
        }
    }
}
