<?php

declare(strict_types=1);

namespace Laravel\Converse\Streaming;

use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\ConversationKey;
use Laravel\Converse\SentMessage;

class StreamRelay
{
    public function __construct(
        protected Driver $driver,
        protected ConversationKey $key,
        protected int $intervalMs,
    ) {}

    /**
     * @param  iterable<int, string>  $deltas
     */
    public function relay(iterable $deltas): SentMessage
    {
        $message = $this->driver->send($this->key, '…');

        $buffer = '';
        $lastEdit = microtime(true);

        foreach ($deltas as $delta) {
            $buffer .= $delta;

            if ($buffer === '' || (microtime(true) - $lastEdit) * 1000 < $this->intervalMs) {
                continue;
            }

            $message = $this->driver->edit($message, $this->repair($buffer));

            $lastEdit = microtime(true);
        }

        return $buffer === '' ? $message : $this->driver->edit($message, $buffer);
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
