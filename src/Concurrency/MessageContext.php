<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Laravel\Converse\Message;

class MessageContext
{
    public readonly int $totalSinceLastHandler;

    /**
     * @param  array<int, Message>  $skipped
     */
    public function __construct(public readonly array $skipped)
    {
        $this->totalSinceLastHandler = count($skipped) + 1;
    }
}
