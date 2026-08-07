<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Generator;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Stringable;

class StreamAdapter
{
    /**
     * @return Generator<int, string>
     */
    public static function deltas(mixed $stream): Generator
    {
        if (is_string($stream) || $stream instanceof Stringable) {
            yield (string) $stream;

            return;
        }

        if (! is_iterable($stream)) {
            return;
        }

        $lastMessageId = null;

        foreach ($stream as $chunk) {
            $delta = static::text($chunk, $lastMessageId);

            if ($delta !== '') {
                yield $delta;
            }
        }
    }

    protected static function text(mixed $chunk, ?string &$lastMessageId): string
    {
        if ($chunk instanceof TextDelta) {
            $boundary = $lastMessageId !== null && $chunk->messageId !== $lastMessageId;

            $lastMessageId = $chunk->messageId;

            return $boundary ? "\n\n".$chunk->delta : $chunk->delta;
        }

        if ($chunk instanceof StreamEvent) {
            return '';
        }

        if (is_string($chunk) || $chunk instanceof Stringable) {
            return (string) $chunk;
        }

        return '';
    }
}
