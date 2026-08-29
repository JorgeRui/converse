<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsCreateDirectMessages extends Driver
{
    public function openDirectMessage(string $recipient): ThreadId;
}
