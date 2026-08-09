<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface SupportsPolling extends Driver
{
    /**
     * @return array<int, array<mixed>>
     */
    public function updates(int $offset, int $timeout = 30): array;
}
