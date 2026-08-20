<?php

declare(strict_types=1);

namespace Laravel\Converse;

enum MessageType: string
{
    case Message = 'message';

    case Mention = 'mention';

    case DirectMessage = 'direct_message';

    case Command = 'command';

    public static function fromMessage(Message $message): self
    {
        return match (true) {
            $message->isDirectMessage => self::DirectMessage,
            $message->isMention => self::Mention,
            default => self::Message,
        };
    }
}
