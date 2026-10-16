<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

use Laravel\Converse\Exceptions\ConverseException;

enum WebTransport: string
{
    case Stream = 'stream';

    case Poll = 'poll';

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $transport = (string) ($config['transport'] ?? self::Stream->value);

        return self::tryFrom($transport)
            ?? throw new ConverseException("Web transport [{$transport}] is not supported. Use [stream] or [poll].");
    }
}
