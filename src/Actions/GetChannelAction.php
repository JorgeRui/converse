<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ChannelInfo;

class GetChannelAction extends Action
{
    public function handle(Thread $thread): ?ChannelInfo
    {
        return $this->optionalDriverFor($thread, SupportsGetChannels::class)
            ?->channelInfo($thread->threadId()->channelId());
    }
}
