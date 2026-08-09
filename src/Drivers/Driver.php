<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers;

use Illuminate\Http\Request;
use Laravel\Converse\Author;
use Laravel\Converse\Contracts\Drivers\Driver as DriverContract;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Streaming\StreamRelay;
use Laravel\Converse\ThreadId;

abstract class Driver implements DriverContract
{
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

    public function isRetry(Request $request): bool
    {
        return false;
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        return new StreamRelay($this, $threadId, (int) config('converse.streaming.interval'))->relay($deltas);
    }

    public function mention(Author|string $user): string
    {
        return $this->userId($user);
    }

    protected function token(string $configKey): string
    {
        return (string) ($this->config[$configKey] ?? '');
    }

    protected function userId(Author|string $user): string
    {
        return $user instanceof Author ? $user->id : $user;
    }
}
