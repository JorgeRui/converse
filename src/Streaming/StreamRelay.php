<?php

declare(strict_types=1);

namespace Laravel\Converse\Streaming;

use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\ValueObjects\SentMessage;
use Laravel\Converse\ValueObjects\ThreadId;

class StreamRelay
{
    public function __construct(
        protected SupportsMessageEditing $driver,
        protected ThreadId $threadId,
        protected int $intervalMs,
    ) {}

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function relay(iterable $deltas): SentMessage
    {
        $message = $this->driver->send($this->threadId, '…');

        $buffer = '';
        $rendered = '';
        $lastEdit = microtime(true);

        foreach ($deltas as $delta) {
            $buffer .= $delta;

            if ($buffer === '') {
                continue;
            }

            if ((microtime(true) - $lastEdit) * 1000 < $this->intervalMs) {
                continue;
            }

            $rendered = $this->repair($buffer);
            $message = $this->driver->edit($message, $rendered);

            $lastEdit = microtime(true);
        }

        return $buffer === '' || $rendered === $buffer ? $message : $this->driver->edit($message, $buffer);
    }

    protected function repair(string $text): string
    {
        if (substr_count($text, '```') % 2 === 1) {
            return $text."\n```";
        }

        if (substr_count($text, '**') % 2 === 1) {
            $text .= '**';
        }

        if (substr_count(str_replace('**', '', $text), '`') % 2 === 1) {
            $text .= '`';
        }

        return $text;
    }
}
