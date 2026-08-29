<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Stringable;

/** @implements Arrayable<string, string> */
readonly class ChannelId implements Arrayable, JsonSerializable, Stringable
{
    public function __construct(
        public string $connection,
        public string $channel,
    ) {}

    public function encode(): string
    {
        return $this->connection.':'.rawurlencode($this->channel);
    }

    public static function decode(string $encoded): self
    {
        $segments = explode(':', $encoded, 2);

        if (count($segments) !== 2) {
            throw new InvalidIdentifierException("Invalid channel ID [{$encoded}].");
        }

        return new self($segments[0], rawurldecode($segments[1]));
    }

    public function externalId(): string
    {
        return rawurlencode($this->channel);
    }

    public function externalIdPrefix(): string
    {
        return $this->externalId().':';
    }

    public function toThreadId(?string $thread = null): ThreadId
    {
        return new ThreadId($this->connection, $this->channel, $thread);
    }

    public function __toString(): string
    {
        return $this->encode();
    }

    /**
     * @return array{connection: string, channel: string}
     */
    public function toArray(): array
    {
        return [
            'connection' => $this->connection,
            'channel' => $this->channel,
        ];
    }

    /**
     * @return array{connection: string, channel: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
