<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsCreateTemplateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteReactions;
use Laravel\Converse\Contracts\Drivers\SupportsGetAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;

enum Capability: string
{
    case CreateAttachment = 'create-attachment';

    case CreateDirectMessage = 'create-direct-message';

    case CreateEphemeralMessage = 'create-ephemeral-message';

    case CreateInlineResponse = 'create-inline-response';

    case CreateReaction = 'create-reaction';

    case CreateReadReceipt = 'create-read-receipt';

    case CreateTemplateMessage = 'create-template-message';

    case DeleteMessage = 'delete-message';

    case DeleteReaction = 'delete-reaction';

    case GetAttachment = 'get-attachment';

    case GetChannel = 'get-channel';

    case GetUser = 'get-user';

    case ListMessages = 'list-messages';

    case UpdateMessage = 'update-message';

    case UpdateStatus = 'update-status';

    public function supportedBy(Driver $driver): bool
    {
        return match ($this) {
            self::CreateAttachment => $driver instanceof SupportsCreateAttachments,
            self::CreateDirectMessage => $driver instanceof SupportsCreateDirectMessages,
            self::CreateEphemeralMessage => $driver instanceof SupportsCreateEphemeralMessages,
            self::CreateInlineResponse => $driver instanceof SupportsCreateInlineResponses,
            self::CreateReaction => $driver instanceof SupportsCreateReactions,
            self::CreateReadReceipt => $driver instanceof SupportsCreateReadReceipts,
            self::CreateTemplateMessage => $driver instanceof SupportsCreateTemplateMessages,
            self::DeleteMessage => $driver instanceof SupportsDeleteMessages,
            self::DeleteReaction => $driver instanceof SupportsDeleteReactions,
            self::GetAttachment => $driver instanceof SupportsGetAttachments,
            self::GetChannel => $driver instanceof SupportsGetChannels,
            self::GetUser => $driver instanceof SupportsGetUsers,
            self::ListMessages => $driver instanceof SupportsListMessages,
            self::UpdateMessage => $driver instanceof SupportsUpdateMessages,
            self::UpdateStatus => $driver instanceof SupportsUpdateStatuses,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CreateAttachment => 'sending attachments',
            self::CreateDirectMessage => 'direct messages',
            self::CreateEphemeralMessage => 'ephemeral messages',
            self::CreateInlineResponse => 'inline responses',
            self::CreateReaction => 'adding reactions',
            self::CreateReadReceipt => 'read receipts',
            self::CreateTemplateMessage => 'templates',
            self::DeleteMessage => 'deleting messages',
            self::DeleteReaction => 'removing reactions',
            self::GetAttachment => 'receiving attachments',
            self::GetChannel => 'channel metadata',
            self::GetUser => 'user lookups',
            self::ListMessages => 'message history',
            self::UpdateMessage => 'editing messages',
            self::UpdateStatus => 'typing indicators',
        };
    }
}
