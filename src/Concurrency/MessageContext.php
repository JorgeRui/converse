<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Laravel\Converse\Message;

class MessageContext
{
    /**
     * @param  array<int, Message>  $skipped
     */
    public function __construct(public readonly array $skipped) {}
}
