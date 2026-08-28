<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentContext;

class Converse
{
    /** @return Collection<int, Tool> */
    public static function threadContext(): Collection
    {
        return self::unattended([
            new ListMessages,
            new ListUsers,
            new GetUser,
            new GetChannel,
        ]);
    }

    /** @return Collection<int, Tool> */
    public static function messaging(): Collection
    {
        return self::unattended([
            new CreateMessage,
            new UpdateMessage,
            new DeleteMessage,
            new CreateReaction,
            new DeleteReaction,
            new UpdateStatus,
        ]);
    }

    /** @return Collection<int, Tool> */
    public static function all(): Collection
    {
        return self::threadContext()
            ->merge(self::messaging())
            ->merge(self::unattended([
                new CreateSubscription,
                new DeleteSubscription,
            ]));
    }

    /**
     * @param  array<int, Tool>  $tools
     * @return Collection<int, Tool>
     */
    protected static function unattended(array $tools): Collection
    {
        if (! Container::getInstance()->make(AgentContext::class)->active()) {
            return new Collection;
        }

        return new Collection(array_map(
            fn (Tool $tool): Tool => $tool instanceof Approvable ? $tool->withoutApproval() : $tool,
            $tools,
        ));
    }
}
