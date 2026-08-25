<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Generator;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Stringable;

class StreamAdapter
{
    protected ?string $lastMessageId = null;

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

        $adapter = new self;

        foreach ($stream as $chunk) {
            if (($delta = $adapter->text($chunk)) !== '') {
                yield $delta;
            }
        }
    }

    public function text(mixed $chunk): string
    {
        if ($chunk instanceof TextDelta) {
            $boundary = $this->lastMessageId !== null && $chunk->messageId !== $this->lastMessageId;

            $this->lastMessageId = $chunk->messageId;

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
