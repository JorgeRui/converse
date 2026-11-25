<?php

declare(strict_types=1);

namespace Laravel\Converse\Accounts;

use Carbon\CarbonImmutable;

class LinkCode
{
    public function __construct(
        protected string $code,
        protected string $connection,
        protected ?string $url,
        protected CarbonImmutable $expiresAt,
    ) {}

    public function code(): string
    {
        return $this->code;
    }

    public function connection(): string
    {
        return $this->connection;
    }

    public function url(): ?string
    {
        return $this->url;
    }

    public function expiresAt(): CarbonImmutable
    {
        return $this->expiresAt;
    }
}
