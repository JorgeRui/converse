<?php

declare(strict_types=1);

namespace Laravel\Converse;

use InvalidArgumentException;
use Stringable;

final class ConversationKey implements Stringable
{
    public function __construct(
        public string $connection,
        public string $channel,
        public ?string $thread = null,
    ) {}

    public function encode(): string
    {
        return $this->connection.':'.self::encodeSegment($this->channel).':'.self::encodeSegment($this->thread ?? '');
    }

    public static function decode(string $encoded): self
    {
        $segments = explode(':', $encoded, 3);

        if (count($segments) !== 3) {
            throw new InvalidArgumentException("Invalid conversation key [{$encoded}].");
        }

        $thread = self::decodeSegment($segments[2]);

        return new self($segments[0], self::decodeSegment($segments[1]), $thread === '' ? null : $thread);
    }

    protected static function encodeSegment(string $segment): string
    {
        return rtrim(strtr(base64_encode($segment), '+/', '-_'), '=');
    }

    protected static function decodeSegment(string $segment): string
    {
        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException("Invalid conversation key segment [{$segment}].");
        }

        return $decoded;
    }

    public function __toString(): string
    {
        return $this->encode();
    }
}
