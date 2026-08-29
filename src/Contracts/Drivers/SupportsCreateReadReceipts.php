<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface SupportsCreateReadReceipts extends Driver
{
    public function markAsRead(string $messageId): void;
}
