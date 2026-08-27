<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;

class ConverseTools
{
    /** @return Collection<int, Tool> */
    public static function threadContext(): Collection
    {
        return self::unattended([
            new GetMessages,
            new ListParticipants,
            new GetUser,
            new GetChannelInfo,
        ]);
    }

    /** @return Collection<int, Tool> */
    public static function messaging(): Collection
    {
        return self::unattended([
            new SendMessage,
            new EditMessage,
            new DeleteMessage,
            new ReactToMessage,
            new RemoveReaction,
            new UpdateAgentStatus,
        ]);
    }

    /** @return Collection<int, Tool> */
    public static function all(): Collection
    {
        return self::threadContext()
            ->merge(self::messaging())
            ->merge(self::unattended([
                new SubscribeToThread,
                new UnsubscribeFromThread,
            ]));
    }

    /**
     * @param  array<int, Tool>  $tools
     * @return Collection<int, Tool>
     */
    protected static function unattended(array $tools): Collection
    {
        return new Collection(array_map(
            fn (Tool $tool): Tool => $tool instanceof Approvable ? $tool->withoutApproval() : $tool,
            $tools,
        ));
    }
}
