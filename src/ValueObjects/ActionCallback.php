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
        public ?string $bot = null,
        public bool $once = false,
    ) {}

    public function matches(Action $action, ?string $bot = null): bool
    {
        return $this->channelId->encode() === $action->threadId->channelId()->encode()
            && $this->actionId === $action->actionId
            && ($this->bot === null || $this->bot === $bot);
    }
}
