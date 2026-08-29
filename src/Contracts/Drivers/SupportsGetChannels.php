<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ChannelInfo;

interface SupportsGetChannels extends Driver
{
    public function channelInfo(ChannelId $channelId): ChannelInfo;
}
