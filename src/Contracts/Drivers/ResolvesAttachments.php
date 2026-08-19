<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface ResolvesAttachments extends Driver
{
    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function attachment(string $reference): array;
}
