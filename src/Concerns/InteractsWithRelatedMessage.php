<?php

declare(strict_types=1);

namespace Laravel\Converse\Concerns;

use Laravel\Converse\Message;

trait InteractsWithRelatedMessage
{
    protected ?Message $relatedMessage = null;

    public function relatedMessage(): ?Message
    {
        if ($this->messageId === null || $this->relatedMessage !== null) {
            return $this->relatedMessage;
        }

        // ponytail: a miss re-queries history on every call; memoize the miss if it shows up in traces.
        foreach ($this->thread()->messages() as $message) {
            if ($message->id === $this->messageId) {
                return $this->relatedMessage = $message;
            }
        }

        return null;
    }
}
