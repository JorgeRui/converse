<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface ProvidesDeepLinks extends Driver
{
    public function deepLink(string $payload): ?string;
}
