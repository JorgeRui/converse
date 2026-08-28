<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers;

use GuzzleHttp\Handler\CurlHandler;
use Laravel\Converse\Contracts\Drivers\Driver as DriverContract;
use Laravel\Converse\ValueObjects\User;

abstract class Driver implements DriverContract
{
    protected ?CurlHandler $handler = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(protected array $config) {}

    public function connection(): string
    {
        return (string) ($this->config['name'] ?? '');
    }

    public function platform(): string
    {
        return (string) ($this->config['driver'] ?? $this->connection());
    }

    public function mention(User|string $user): string
    {
        return $this->userId($user);
    }

    protected function handler(): CurlHandler
    {
        return $this->handler ??= new CurlHandler;
    }

    protected function token(string $configKey): string
    {
        return (string) ($this->config[$configKey] ?? '');
    }

    protected function userId(User|string $user): string
    {
        return $user instanceof User ? $user->id : $user;
    }
}
