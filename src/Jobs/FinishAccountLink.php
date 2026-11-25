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
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Jobs\Concerns\RunsOnConverseQueue;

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

    public function handle(AccountLinker $linker, BotRegistrar $registrar, ConcurrencyManager $concurrency): void
    {
        $link = $this->link();

        if ($linker->firstConfirmation($link)) {
            $link->isEphemeral()
                ? $link->thread()->sendEphemeral($linker->linkedMessage(), $link->user())
                : $link->thread()->send($linker->linkedMessage());
        }

        if ($link->messageId() !== null && $registrar->has($link->bot())) {
            $concurrency->requeue($registrar->get($link->bot()), $link->messageId());
        }
    }
}
