<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\MessageUpdated;

interface HandlesMessageUpdates
{
    public function handleMessageUpdate(MessageUpdated $event): void;
}
