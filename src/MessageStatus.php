<?php

declare(strict_types=1);

namespace Laravel\Converse;

enum MessageStatus: string
{
    case Pending = 'pending';

    case Processed = 'processed';
}
