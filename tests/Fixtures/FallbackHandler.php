<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesFallback;

class FallbackHandler implements HandlesFallback
{
    public static ?Closure $callback = null;

    public function handleFallback(BotEvent $event): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)($event);
        }
    }
}
