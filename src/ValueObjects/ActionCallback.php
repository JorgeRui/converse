<?php

declare(strict_types=1);

namespace Laravel\Converse\ValueObjects;

use Laravel\Converse\BotEvents\Action;

readonly class ActionCallback
{
    public function __construct(
        public string $url,
        public ?string $value,
        public ChannelId $channelId,
        public string $actionId,
    ) {}

    public function matches(Action $action): bool
    {
        return $this->channelId->encode() === $action->threadId->channelId()->encode()
            && $this->actionId === $action->actionId;
    }
}
