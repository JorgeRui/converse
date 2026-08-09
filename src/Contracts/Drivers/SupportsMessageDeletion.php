<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\SentMessage;

interface SupportsMessageDeletion extends Driver
{
    public function delete(SentMessage $message): void;
}
