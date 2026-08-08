<?php

declare(strict_types=1);

namespace Laravel\Converse\Notifications;

final class DirectMessageRoute
{
    public function __construct(
        public string $connection,
        public string $recipient,
    ) {}

    public static function make(string $connection, string $recipient): self
    {
        return new self($connection, $recipient);
    }
}
