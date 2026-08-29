<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\ValueObjects\Attachment;

interface SupportsGetAttachments extends Driver
{
    public function download(Attachment $attachment, int $maxBytes, int $timeout): string;
}
