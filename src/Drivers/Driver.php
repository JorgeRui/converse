<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers;

use Illuminate\Http\Request;
use Laravel\Converse\Contracts\Driver as DriverContract;
use Laravel\Converse\Contracts\SupportsStreaming;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Streaming\StreamRelay;
use Laravel\Converse\ThreadId;

abstract class Driver implements DriverContract, SupportsStreaming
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

    public function handles(Request $request): bool
    {
        return false;
    }

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        return (new StreamRelay($this, $threadId, (int) config('converse.streaming.interval')))->relay($deltas);
    }

    protected function token(string $configKey): string
    {
        return (string) ($this->config[$configKey] ?? '');
    }
}
