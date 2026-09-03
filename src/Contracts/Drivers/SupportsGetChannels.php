<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ChannelInfo;
use Laravel\Converse\Thread;

interface SupportsGetChannels extends Driver
{
    public function channelInfo(Thread $channel): ChannelInfo;
}
