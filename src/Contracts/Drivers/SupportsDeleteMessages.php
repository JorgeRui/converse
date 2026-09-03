<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\SentMessage;

interface SupportsDeleteMessages extends Driver
{
    public function deleteMessage(SentMessage $message): void;
}
