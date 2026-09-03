<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Thread;

interface SupportsCreateDirectMessages extends Driver
{
    public function createDirectMessage(string $recipient): Thread;
}
