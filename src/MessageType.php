<?php

declare(strict_types=1);

namespace Laravel\Converse;

enum MessageType: string
{
    case Message = 'message';

    case Mention = 'mention';

    case Command = 'command';

    public static function fromMessage(Message $message): self
    {
        return $message->isMention ? self::Mention : self::Message;
    }
}
