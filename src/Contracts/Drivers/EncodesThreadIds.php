<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface EncodesThreadIds extends Driver
{
    public function encodeThreadId(string $channel, ?string $id): string;

    /**
     * @return array{0: string, 1: string|null}
     */
    public function decodeThreadId(string $encoded): array;
}
