<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Closure;

interface SupportsListening extends Driver
{
    /**
     * @param  Closure(array<string, mixed>): void  $dispatch
     */
    public function listen(Closure $dispatch, ?int $seconds = null, bool $once = false): void;
}
