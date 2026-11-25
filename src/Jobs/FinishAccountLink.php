<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Jobs\Concerns\RunsOnConverseQueue;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Routing\EventRouter;

class FinishAccountLink implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RunsOnConverseQueue;

    /**
     * @param  array<string, mixed>  $link
     */
    public function __construct(protected array $link)
    {
        $this->onConverseQueue();
    }

    public function link(): PendingLink
    {
        return PendingLink::fromStoredArray($this->link);
    }

    public function handle(AccountLinker $linker, BotRegistrar $registrar, ThreadCoordinator $coordinator, EventRouter $router): void
    {
        $link = $this->link();

        if ($linker->firstConfirmation($link)) {
            $link->isEphemeral()
                ? $link->thread()->sendEphemeral($linker->linkedMessage(), $link->user())
                : $link->thread()->send($linker->linkedMessage());
        }

        $row = $link->messageId() === null ? null : ConverseManager::messageModel()::query()->with('thread')->find($link->messageId());

        if (! $row instanceof MessageModel || ! $registrar->has($link->bot())) {
            return;
        }

        $bot = $registrar->get($link->bot());
        $message = $row->toEvent();
        $thread = $message->thread()->withBot($bot->name())->withUser($message->user())->withDirectMessage($message->isDirectMessage());

        $coordinator->withThreadLock($thread, fn () => $router->route($bot, $message, $thread));
    }
}
