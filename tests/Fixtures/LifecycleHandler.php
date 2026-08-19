<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesEvents;
use Laravel\Converse\Contracts\HandlesMessageDeletions;
use Laravel\Converse\Contracts\HandlesMessageUpdates;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageUpdated;

class LifecycleHandler implements HandlesEvents, HandlesMessageDeletions, HandlesMessageUpdates
{
    public static ?Closure $callback = null;

    public function handle(BotEvent $event): void
    {
        if (self::$callback instanceof Closure) {
            (self::$callback)('event', $event);
        }
    }

    public function handleMessageUpdate(MessageUpdated $event): void
    {
        if (self::$callback instanceof Closure) {
            (self::$callback)('updated', $event);
        }
    }

    public function handleMessageDeleted(MessageDeleted $event): void
    {
        if (self::$callback instanceof Closure) {
            (self::$callback)('deleted', $event);
        }
    }
}
