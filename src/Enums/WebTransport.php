<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

enum WebTransport: string
{
    case Stream = 'stream';

    case Poll = 'poll';
}
