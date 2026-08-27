<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsChannelInfo;
use Laravel\Converse\Contracts\Drivers\SupportsDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsHistory;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsMessageDeletion;
use Laravel\Converse\Contracts\Drivers\SupportsMessageEditing;
use Laravel\Converse\Contracts\Drivers\SupportsReactions;
use Laravel\Converse\Contracts\Drivers\SupportsReadReceipts;
use Laravel\Converse\Contracts\Drivers\SupportsTemplates;
use Laravel\Converse\Contracts\Drivers\SupportsTyping;
use Laravel\Converse\Contracts\Drivers\SupportsUserLookup;

enum Capability: string
{
    case CreateDirectMessage = 'create-direct-message';

    case CreateEphemeralMessage = 'create-ephemeral-message';

    case CreateInlineResponse = 'create-inline-response';

    case CreateReaction = 'create-reaction';

    case CreateReadReceipt = 'create-read-receipt';

    case CreateTemplateMessage = 'create-template-message';

    case DeleteMessage = 'delete-message';

    case DeleteReaction = 'delete-reaction';

    case GetChannel = 'get-channel';

    case GetUser = 'get-user';

    case ListMessages = 'list-messages';

    case UpdateMessage = 'update-message';

    case UpdateStatus = 'update-status';

    public function supportedBy(Driver $driver): bool
    {
        return match ($this) {
            self::CreateDirectMessage => $driver instanceof SupportsDirectMessages,
            self::CreateEphemeralMessage => $driver instanceof SupportsEphemeralMessages,
            self::CreateInlineResponse => $driver instanceof SupportsInlineResponses,
            self::CreateReaction, self::DeleteReaction => $driver instanceof SupportsReactions,
            self::CreateReadReceipt => $driver instanceof SupportsReadReceipts,
            self::CreateTemplateMessage => $driver instanceof SupportsTemplates,
            self::DeleteMessage => $driver instanceof SupportsMessageDeletion,
            self::GetChannel => $driver instanceof SupportsChannelInfo,
            self::GetUser => $driver instanceof SupportsUserLookup,
            self::ListMessages => $driver instanceof SupportsHistory,
            self::UpdateMessage => $driver instanceof SupportsMessageEditing,
            self::UpdateStatus => $driver instanceof SupportsTyping,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::CreateDirectMessage => 'direct messages',
            self::CreateEphemeralMessage => 'ephemeral messages',
            self::CreateInlineResponse => 'inline responses',
            self::CreateReaction, self::DeleteReaction => 'reactions',
            self::CreateReadReceipt => 'read receipts',
            self::CreateTemplateMessage => 'templates',
            self::DeleteMessage => 'deleting messages',
            self::GetChannel => 'channel metadata',
            self::GetUser => 'user lookups',
            self::ListMessages => 'message history',
            self::UpdateMessage => 'editing messages',
            self::UpdateStatus => 'typing indicators',
        };
    }
}
