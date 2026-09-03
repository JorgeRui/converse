<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Thread;

interface SupportsUpdateStatuses extends Driver
{
    public function updateStatus(Thread $thread, ?string $messageId = null, ?string $status = null): void;
}
