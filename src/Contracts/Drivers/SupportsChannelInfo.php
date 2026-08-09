<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ChannelInfo;
use Laravel\Converse\ThreadId;

interface SupportsChannelInfo extends Driver
{
    public function channelInfo(ThreadId $threadId): ChannelInfo;
}
