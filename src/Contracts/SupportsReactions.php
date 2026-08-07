<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\SentMessage;

interface SupportsReactions extends Driver
{
    public function react(SentMessage $message, string $emoji): void;
}
