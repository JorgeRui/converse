<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Stringable;

/** @implements Arrayable<string, string|null> */
readonly class ThreadId implements Arrayable, JsonSerializable, Stringable
{
    public function __construct(
        public string $connection,
        public string $channel,
        public ?string $thread = null,
    ) {}

    public function encode(): string
    {
        return $this->connection.':'.$this->channelId()->externalIdPrefix().rawurlencode($this->thread ?? '');
    }

    public function externalId(): string
    {
        return $this->thread === null
            ? $this->channelId()->externalId()
            : $this->channelId()->externalIdPrefix().rawurlencode($this->thread);
    }

    public static function fromExternalId(string $connection, string $externalId): self
    {
        [$channel, $thread] = array_pad(explode(':', $externalId, 2), 2, '');

        return new self($connection, rawurldecode($channel), $thread === '' ? null : rawurldecode($thread));
    }

    public static function decode(string $encoded): self
    {
        $segments = explode(':', $encoded, 3);

        if (count($segments) !== 3) {
            throw new InvalidIdentifierException("Invalid thread ID [{$encoded}].");
        }

        $thread = rawurldecode($segments[2]);

        return new self($segments[0], rawurldecode($segments[1]), $thread === '' ? null : $thread);
    }

    public function channelId(): ChannelId
    {
        return new ChannelId($this->connection, $this->channel);
    }

    public function __toString(): string
    {
        return $this->encode();
    }

    /**
     * @return array{connection: string, channel: string, thread: string|null}
     */
    public function toArray(): array
    {
        return [
            'connection' => $this->connection,
            'channel' => $this->channel,
            'thread' => $this->thread,
        ];
    }

    /**
     * @return array{connection: string, channel: string, thread: string|null}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
