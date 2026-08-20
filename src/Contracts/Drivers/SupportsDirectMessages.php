<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\ThreadId;

interface SupportsDirectMessages extends Driver
{
    public function openDirectMessage(string $recipient): ThreadId;
}
