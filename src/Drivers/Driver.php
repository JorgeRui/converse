<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers;

use GuzzleHttp\Handler\CurlHandler;
use Laravel\Converse\Contracts\Drivers\Driver as DriverContract;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Streaming\StreamRelay;
use Laravel\Converse\ValueObjects\Author;
use Laravel\Converse\ValueObjects\Markdown;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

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

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function stream(ThreadId $threadId, iterable $deltas): SentMessage
    {
        if (! $this instanceof SupportsMessageEditing) {
            $content = '';

            foreach ($deltas as $delta) {
                $content .= $delta;
            }

            return $content === ''
                ? new SentMessage($threadId, '')
                : $this->send($threadId, Markdown::make($content));
        }

        return new StreamRelay($this, $threadId, config()->integer('converse.streaming.interval', 1000))->relay($deltas);
    }

    public function mention(Author|string $user): string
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

    protected function userId(Author|string $user): string
    {
        return $user instanceof Author ? $user->id : $user;
    }
}
